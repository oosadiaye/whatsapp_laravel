<?php

declare(strict_types=1);

namespace App\Livewire\Tenants;

use App\Models\Platform;
use App\Models\PlatformTenant;
use App\Services\Tenants\TenantContactSync;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The directory of every tenant mirrored from the connected platforms: filters, search, per-platform counts and a
 * profile side panel. Filters live in the URL so a view can be shared or bookmarked; because URL values can be edited
 * by hand they are sanitised on every use, never trusted.
 */
class TenantList extends Component
{
    use WithPagination;

    public const PER_PAGE = 25;

    /** Most tenants one "Message these" action will take (keeps one click from creating a huge group). */
    public const MESSAGE_LIMIT = 1000;

    /** Most tenants the pick-from-a-list dropdown shows (narrow with the filters beyond this). */
    public const PICKER_LIMIT = 500;

    /** Sortable columns (anything else falls back to name). */
    private const SORTS = ['name', 'status', 'plan', 'last_active_at', 'trial_ends_at', 'remote_created_at'];

    #[Url(as: 'platform', except: '')]
    public string $platform = '';

    #[Url(as: 'status', except: '')]
    public string $status = '';

    #[Url(as: 'plan', except: '')]
    public string $plan = '';

    #[Url(as: 'trial', except: '')]
    public string $trialDays = '';

    #[Url(as: 'inactive', except: '')]
    public string $inactiveDays = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'removed', except: false)]
    public bool $showRemoved = false;

    #[Url(as: 'sort', except: 'name')]
    public string $sort = 'name';

    #[Url(as: 'dir', except: 'asc')]
    public string $dir = 'asc';

    #[Locked]
    public ?int $openId = null;

    /** @var list<int> tenant ids ticked in the list (kept across pages) */
    public array $selected = [];

    /** True when "all N matching the filters" was chosen instead of individual rows. */
    public bool $allMatching = false;

    public function mount(): void
    {
        $this->authorizeView();
    }

    /** Any filter change goes back to page one. */
    public function updated(string $name): void
    {
        // Ticking rows or opening the panel is not a filter change; anything else is, and the old selection no longer
        // describes what is on screen (especially "all matching").
        if ($name === 'openId' || $name === 'selected' || str_starts_with($name, 'selected.') || $name === 'allMatching') {
            return;
        }

        $this->resetPage();
        $this->clearSelection();
    }

    /** Picking tenants one by one (rows or dropdown) replaces an "all matching" choice. */
    public function updatedSelected(): void
    {
        $this->allMatching = false;
    }

    public function sortBy(string $column): void
    {
        $column = in_array($column, self::SORTS, true) ? $column : 'name';
        $this->dir = ($this->sort === $column && $this->dir === 'asc') ? 'desc' : 'asc';
        $this->sort = $column;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['platform', 'status', 'plan', 'trialDays', 'inactiveDays', 'search', 'showRemoved']);
        $this->clearSelection();   // reset() does not trigger updated(), and "all matching" no longer means what was on screen
        $this->resetPage();
    }

    public function selectPage(): void
    {
        $this->authorizeView();
        $this->allMatching = false;
        $this->selected = $this->filtered()->whereNull('removed_remote_at')
            ->orderBy($this->sortColumn(), $this->sortDirection())->orderBy('id')
            ->forPage($this->getPage(), self::PER_PAGE)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    public function selectAllMatching(): void
    {
        $this->authorizeView();
        $this->selected = [];
        $this->allMatching = true;
    }

    public function clearSelection(): void
    {
        $this->selected = [];
        $this->allMatching = false;
    }

    /**
     * "Message these": turn the chosen tenants' owners into Contacts, put them in a group, and open the EXISTING
     * campaign page with that group ticked. Nothing is sent here; the person reviews and sends there, and the usual
     * unsubscribe / suppression handling applies.
     */
    public function messageSelected(string $channel, TenantContactSync $contacts): void
    {
        $this->authorizeView();
        abort_unless(in_array($channel, ['whatsapp', 'email'], true), 422);
        abort_unless((bool) auth()->user()->can($channel === 'whatsapp' ? 'campaigns.create' : 'email.create'), 403);

        $tenants = $this->messageTargets();
        if ($tenants === null) {
            $this->dispatch('notify', message: $this->selectionTooLarge()
                ? 'That is more than '.number_format(self::MESSAGE_LIMIT).' tenants at once. Narrow the filters or tick fewer, then try again.'
                : ($this->allMatching ? 'No tenants match these filters.' : 'Tick at least one tenant first.'), type: 'error');

            return;
        }

        $user = auth()->user();
        $found = collect();
        $skipped = 0;
        foreach ($tenants as $tenant) {
            // linkTenant: false, so this person's copy never replaces the platform sync's link to the owner's Contact.
            $contact = $contacts->upsertOwner($tenant, $user, linkTenant: false, reviveDeleted: true);   // an explicit request may bring back a deleted Contact
            $contact === null ? $skipped++ : $found->push($contact);
        }

        if ($found->isEmpty()) {
            $this->dispatch('notify', message: 'None of these tenants has a usable phone number or email, so there is nobody to message.', type: 'error');

            return;
        }

        $unique = $found->unique('id')->values();
        // Always a NEW group: a draft or scheduled campaign may already point at an earlier one, and its audience must not change under it.
        $group = $contacts->createMessageGroup($user, $this->groupName($tenants), 'Created from the Tenants list.');
        $contacts->replaceMembers($group, $unique);

        session()->flash('success', 'Group "'.$group->name.'" now holds '.$unique->count().' tenant '.Str::plural('owner', $unique->count())
            .($skipped > 0 ? ' ('.$skipped.' '.Str::plural('tenant', $skipped).' had no phone or email and '.($skipped === 1 ? 'was' : 'were').' left out)' : '')
            .'. Review the message below and send when ready.');

        $this->redirect(route($channel === 'whatsapp' ? 'campaigns.create' : 'email-campaigns.create', ['group' => $group->id]));
    }

    public function openTenant(int $id): void
    {
        $this->authorizeView();
        $this->openId = PlatformTenant::query()->findOrFail($id)->id;
    }

    public function closeTenant(): void
    {
        $this->openId = null;
    }

    public function render()
    {
        $this->authorizeView();

        $tenants = $this->filtered()
            ->with('platform:id,name,slug')
            ->orderBy($this->sortColumn(), $this->sortDirection())
            ->orderBy('id')
            ->paginate(self::PER_PAGE);

        $open = $this->openId !== null ? PlatformTenant::query()->with('platform:id,name,slug,sync_contacts')->find($this->openId) : null;

        return view('livewire.tenants.tenant-list', [
            'tenants' => $tenants,
            'open' => $open,
            'platforms' => Platform::query()
                ->withCount(['tenants as live_count' => fn (Builder $q) => $q->whereNull('removed_remote_at')])
                ->orderBy('name')->get(['id', 'name']),
            'pickable' => $this->filtered()->whereNull('removed_remote_at')->with('platform:id,name')
                ->orderBy('name')->orderBy('id')->limit(self::PICKER_LIMIT + 1)->get(['id', 'platform_id', 'name']),
            'plans' => $this->availablePlans(),
            'statuses' => [...PlatformTenant::STATUSES, PlatformTenant::STATUS_UNKNOWN],
            'tz' => (string) config('app.business_timezone'),
            'hasFilters' => $this->hasFilters(),
            'canManage' => (bool) auth()->user()?->can('tenants.manage'),
            'selectableTotal' => $this->allMatching ? $this->filtered()->whereNull('removed_remote_at')->count() : 0,
            'canWhatsapp' => (bool) auth()->user()?->can('campaigns.create'),
            'canEmail' => (bool) auth()->user()?->can('email.create'),
        ]);
    }

    /** @return Builder<PlatformTenant> */
    private function filtered(): Builder
    {
        $query = PlatformTenant::query();

        if (! $this->showRemoved) {
            $query->whereNull('removed_remote_at');
        }
        if (ctype_digit($this->platform) && $this->platform !== '') {
            $query->where('platform_id', (int) $this->platform);
        }
        if (in_array($this->status, [...PlatformTenant::STATUSES, PlatformTenant::STATUS_UNKNOWN], true)) {
            $query->where('status', $this->status);
        }
        if ($this->plan !== '' && mb_strlen($this->plan) <= 120) {
            $query->where('plan', $this->plan);
        }
        if (($days = $this->days($this->trialDays)) !== null) {
            $query->whereNotNull('trial_ends_at')->whereBetween('trial_ends_at', [now(), now()->addDays($days)]);
        }
        if (($days = $this->days($this->inactiveDays)) !== null) {
            // Only tenants that report activity: a platform that does not send last_active_at must not make everyone "inactive".
            $query->whereNotNull('last_active_at')->where('last_active_at', '<', now()->subDays($days));
        }
        if (($term = trim($this->search)) !== '' && mb_strlen($term) <= 100) {
            // Wildcards typed by the person are literal. An explicit ESCAPE character, because the default escape differs
            // between MySQL (backslash) and SQLite (none); '!' behaves the same on both. The column names are constants.
            $like = '%'.preg_replace('/([!%_])/', '!$1', $term).'%';
            $query->where(function (Builder $q) use ($like): void {
                foreach (['name', 'domain', 'slug', 'owner_name', 'owner_email'] as $column) {
                    $q->orWhereRaw($column." LIKE ? ESCAPE '!'", [$like]);
                }
            });
        }

        return $query;
    }

    /**
     * The tenants to message (never ones removed from their platform), or null when nothing is chosen or it is too many.
     *
     * @return Collection<int, PlatformTenant>|null
     */
    private function messageTargets(): ?Collection
    {
        if ($this->allMatching) {
            $query = $this->filtered()->whereNull('removed_remote_at');
        } else {
            $ids = array_slice(array_values(array_unique(array_map('intval', $this->selected))), 0, self::MESSAGE_LIMIT + 1);
            if ($ids === []) {
                return null;
            }
            $query = PlatformTenant::query()->whereIn('id', $ids)->whereNull('removed_remote_at');
        }

        $tenants = $query->with('platform:id,name,slug')->orderBy('id')->limit(self::MESSAGE_LIMIT + 1)->get();

        return $tenants->isEmpty() || $tenants->count() > self::MESSAGE_LIMIT ? null : $tenants;
    }

    private function selectionTooLarge(): bool
    {
        return $this->allMatching
            ? $this->filtered()->whereNull('removed_remote_at')->count() > self::MESSAGE_LIMIT
            : count(array_unique(array_map('intval', $this->selected))) > self::MESSAGE_LIMIT;
    }

    /** "Tenants · Estate · trial, Pro": says where the group came from (kept well under the column size). */
    private function groupName(Collection $tenants): string
    {
        $platforms = $tenants->pluck('platform.name')->unique();
        $where = $platforms->count() === 1 ? (string) $platforms->first() : 'Several platforms';

        $parts = [];
        if ($this->allMatching) {
            if (in_array($this->status, [...PlatformTenant::STATUSES, PlatformTenant::STATUS_UNKNOWN], true)) {
                $parts[] = $this->status;
            }
            if ($this->plan !== '') {
                $parts[] = $this->plan;
            }
            if ($this->days($this->trialDays) !== null) {
                $parts[] = 'trial ends in '.$this->days($this->trialDays).'d';
            }
            if ($this->days($this->inactiveDays) !== null) {
                $parts[] = 'inactive '.$this->days($this->inactiveDays).'d+';
            }
            if (($term = trim($this->search)) !== '') {
                $parts[] = '"'.mb_substr($term, 0, 30).'"';
            }
        }

        $label = $parts === [] ? 'selection' : implode(', ', $parts);
        $when = now(config('app.business_timezone'))->format('j M H:i');

        return mb_substr('Tenants · '.$where.' · '.$label, 0, 150).' · '.$when;
    }

    /** @return list<string> */
    private function availablePlans(): array
    {
        return PlatformTenant::query()
            ->when(ctype_digit($this->platform) && $this->platform !== '', fn (Builder $q) => $q->where('platform_id', (int) $this->platform))
            ->whereNotNull('plan')->distinct()->orderBy('plan')->limit(100)->pluck('plan')->all();
    }

    private function days(string $value): ?int
    {
        return ctype_digit($value) && $value !== '' ? max(1, min(3650, (int) $value)) : null;
    }

    private function sortColumn(): string
    {
        return in_array($this->sort, self::SORTS, true) ? $this->sort : 'name';
    }

    private function sortDirection(): string
    {
        return $this->dir === 'desc' ? 'desc' : 'asc';
    }

    private function hasFilters(): bool
    {
        return $this->platform !== '' || $this->status !== '' || $this->plan !== '' || $this->trialDays !== ''
            || $this->inactiveDays !== '' || trim($this->search) !== '' || $this->showRemoved;
    }

    private function authorizeView(): void
    {
        abort_unless((bool) auth()->user()?->can('tenants.view'), 403);
    }
}
