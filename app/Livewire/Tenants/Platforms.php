<?php

declare(strict_types=1);

namespace App\Livewire\Tenants;

use App\Models\Platform;
use App\Rules\SafePlatformUrl;
use App\Services\AuditService;
use App\Services\Tenants\PlatformFeedClient;
use App\Services\Tenants\PlatformFeedException;
use App\Jobs\SyncPlatformJob;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Connect, test, sync and disconnect SaaS platforms. Seeing the list needs tenants.view; every change needs
 * tenants.manage, re-checked on each action (Livewire requests bypass route middleware).
 *
 * The token is write-only: it is never rendered, never held in a public property after saving, and a platform's
 * address cannot be changed without entering the token again (so a saved token can never be re-pointed at a new host).
 */
class Platforms extends Component
{
    public bool $showForm = false;

    #[Locked]
    public ?int $editingId = null;

    public string $name = '';

    public string $baseUrl = '';

    /** Write-only. Blank on edit means "keep the saved one". */
    public string $token = '';

    public int $interval = 15;

    public bool $syncContacts = false;

    /** @var array<int, array{ok: bool, message: string}> last test result per platform id (this page view only) */
    public array $results = [];

    public function mount(): void
    {
        $this->authorizeView();
    }

    public function openForm(?int $id = null): void
    {
        $this->authorizeManage();
        $this->resetValidation();
        $this->reset(['name', 'baseUrl', 'token', 'syncContacts']);
        $this->interval = 15;
        $this->editingId = null;

        if ($id !== null) {
            $platform = Platform::findOrFail($id);
            $this->editingId = $platform->id;
            $this->name = $platform->name;
            $this->baseUrl = $platform->base_url;
            $this->interval = $platform->sync_interval_minutes;
            $this->syncContacts = $platform->sync_contacts;
        }

        $this->showForm = true;
    }

    public function closeForm(): void
    {
        $this->showForm = false;
        $this->reset(['token']);
    }

    public function save(AuditService $audit): void
    {
        $this->authorizeManage();

        $existing = $this->editingId !== null ? Platform::findOrFail($this->editingId) : null;
        $this->baseUrl = $this->normaliseUrl($this->baseUrl);

        // A saved token must never be re-pointed at a different server without the person re-entering it. "Different
        // server" means scheme + host + port, not just the host: another port on the same host is another service.
        $originChanged = $existing !== null && $this->origin($existing->base_url) !== $this->origin($this->baseUrl);

        $this->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('platforms', 'name')->ignore($this->editingId)],
            'baseUrl' => ['required', 'string', 'max:'.SafePlatformUrl::MAX_LENGTH, new SafePlatformUrl, Rule::unique('platforms', 'base_url')->ignore($this->editingId)],
            'token' => [$existing === null || $originChanged ? 'required' : 'nullable', 'string', 'min:8', 'max:512'],
            'interval' => ['required', 'integer', 'in:'.implode(',', Platform::INTERVALS)],
            'syncContacts' => ['boolean'],
        ], [
            'token.required' => $originChanged ? 'You changed the address, so enter the token again.' : 'Enter the token the platform gave you.',
            'name.unique' => 'Another connected platform already has this name. Names must differ so their groups stay separate.',
            'baseUrl.unique' => 'This platform is already connected.',
        ]);

        $attributes = [
            'name' => trim($this->name),
            'base_url' => $this->baseUrl,
            'sync_interval_minutes' => $this->interval,
            'sync_contacts' => $this->syncContacts,
        ];

        if ($existing === null) {
            $platform = $this->createPlatform($attributes);
            $audit->log('platform.created', 'platform', $platform->id, ['name' => $platform->name, 'host' => parse_url($platform->base_url, PHP_URL_HOST)]);
        } else {
            $existing->fill($attributes);
            $tokenChanged = $this->token !== '';
            if ($tokenChanged) {
                $existing->token = $this->token;
            }
            if ($existing->user_id === null) {
                // The person who connected it was deleted; whoever fixes it up now owns its Contacts.
                $existing->user_id = (int) auth()->id();
            }
            if ($originChanged) {
                // The old server's tenants and watermark mean nothing for the new one: start clean instead of asking the new
                // server only for "changes since" a date it never saw, and let the next full pass not mark the old ones gone.
                $existing->tenants()->delete();
                $existing->fill([
                    'sync_cursor' => null, 'last_full_sync_at' => null, 'last_contacts_synced_at' => null, 'last_synced_at' => null,
                    'last_error' => null, 'platform_version' => null, 'tenant_count' => 0, 'last_sync_started_at' => null,
                ]);
            }
            $existing->save();
            $audit->log('platform.updated', 'platform', $existing->id, ['name' => $existing->name, 'token_changed' => $tokenChanged, 'address_changed' => $originChanged]);
        }

        $this->closeForm();
        $this->dispatch('notify', message: 'Platform saved. Press Test connection to check it, then Sync now.', type: 'success');
    }

    /** A real read against the platform: /ping, then the first page, reported in plain words. */
    public function testConnection(int $id, PlatformFeedClient $client): void
    {
        $this->authorizeManage();
        $platform = Platform::findOrFail($id);

        if (RateLimiter::tooManyAttempts('platform-test:'.auth()->id(), 10)) {
            $this->results[$id] = ['ok' => false, 'message' => 'Too many tests in a minute. Wait a little and try again.'];

            return;
        }
        RateLimiter::hit('platform-test:'.auth()->id(), 60);

        try {
            $ping = $client->ping($platform);

            $valid = 0;
            $skipped = 0;
            foreach ($client->pages($platform) as $page) {
                $valid += count($page['items']);
                $skipped += $page['skipped'];
                break; // the first page is enough to check the format
            }

            $platform->forceFill(['platform_version' => $ping['version']])->save();
            $message = 'Connection works. The platform calls itself "'.$ping['platform'].'"'
                .($ping['version'] ? ' (feed version '.$ping['version'].')' : '')
                .($ping['tenant_count'] !== null ? ' and reports '.$ping['tenant_count'].' tenants' : '')
                .'. First page: '.$valid.' valid '.Str::plural('tenant', $valid)
                .($skipped > 0 ? ', '.$skipped.' skipped (each needs an id, a name and a status)' : '').'.';
            $this->results[$id] = ['ok' => true, 'message' => $message];
        } catch (PlatformFeedException $e) {
            $platform->forceFill(['last_error' => Str::limit($e->getMessage(), 300, '')])->save();
            $this->results[$id] = ['ok' => false, 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            // e.g. the saved token can no longer be decrypted after an APP_KEY change
            report($e);
            $this->results[$id] = ['ok' => false, 'message' => 'The test could not run. If the token was saved before the server\'s key changed, edit the platform and enter the token again.'];
        }
    }

    /** Queued, never run inside the web request: a big or slow platform can take minutes. */
    public function syncNow(int $id): void
    {
        $this->authorizeManage();
        $platform = Platform::findOrFail($id);

        if (RateLimiter::tooManyAttempts('platform-sync:'.auth()->id(), 6)) {
            $this->results[$id] = ['ok' => false, 'message' => 'Too many syncs in a minute. Wait a little and try again.'];

            return;
        }
        RateLimiter::hit('platform-sync:'.auth()->id(), 60);

        if (! $platform->is_active) {
            $this->results[$id] = ['ok' => false, 'message' => 'This platform is paused. Resume it first.'];

            return;
        }

        $platform->forceFill(['last_sync_started_at' => now()])->save();
        SyncPlatformJob::dispatch($platform->id);

        $this->results[$id] = ['ok' => true, 'message' => 'Sync started in the background. The numbers above update by themselves when it finishes.'];
    }

    public function toggleActive(int $id, AuditService $audit): void
    {
        $this->authorizeManage();
        $platform = Platform::findOrFail($id);
        $platform->forceFill(['is_active' => ! $platform->is_active])->save();
        $audit->log($platform->is_active ? 'platform.enabled' : 'platform.paused', 'platform', $platform->id, ['name' => $platform->name]);
    }

    public function disconnect(int $id, AuditService $audit): void
    {
        $this->authorizeManage();
        $platform = Platform::findOrFail($id);
        $audit->log('platform.deleted', 'platform', $platform->id, ['name' => $platform->name, 'tenants_removed' => $platform->tenants()->count()]);
        $platform->delete();
        unset($this->results[$id]);

        $this->dispatch('notify', message: 'Platform disconnected. Its tenants were removed from this list.', type: 'success');
    }

    public function render()
    {
        $this->authorizeView();

        return view('livewire.tenants.platforms', [
            'platforms' => Platform::query()->with('owner:id,name')->orderBy('name')->get(
                ['id', 'user_id', 'name', 'slug', 'base_url', 'is_active', 'sync_interval_minutes', 'sync_contacts', 'last_synced_at',
                    'last_error', 'tenant_count', 'platform_version'],
            ),
            'intervals' => Platform::INTERVALS,
            'canManage' => (bool) auth()->user()?->can('tenants.manage'),
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function createPlatform(array $attributes): Platform
    {
        // Two people connecting a platform with the same name at the same moment can pick the same slug; retry once.
        for ($attempt = 1; ; $attempt++) {
            try {
                return Platform::create($attributes + [
                    'user_id' => (int) auth()->id(),
                    'slug' => $this->uniqueSlug($this->name),
                    'token' => $this->token,
                ]);
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 2) {
                    throw $e;
                }
            }
        }
    }

    /** Scheme and host lower-cased and no trailing slash, so "HTTPS://Estate.Example.com/" and "https://estate.example.com" are one address. */
    private function normaliseUrl(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);
        // Anything odd (or carrying a username/password) is left exactly as typed so the address rule can refuse it,
        // instead of being quietly "cleaned" into something that passes.
        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return rtrim($url, '/');
        }

        return strtolower($parts['scheme']).'://'.strtolower($parts['host'])
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .rtrim($parts['path'] ?? '', '/')
            .(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    private function origin(string $url): string
    {
        $parts = parse_url($url) ?: [];
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        return $scheme.'://'.strtolower((string) ($parts['host'] ?? '')).':'.($parts['port'] ?? ($scheme === 'http' ? 80 : 443));
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'platform';
        $slug = $base;
        for ($i = 2; Platform::query()->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }

    private function authorizeView(): void
    {
        abort_unless((bool) auth()->user()?->can('tenants.view'), 403);
    }

    private function authorizeManage(): void
    {
        abort_unless((bool) auth()->user()?->can('tenants.manage'), 403);
    }
}
