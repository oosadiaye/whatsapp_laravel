<?php

declare(strict_types=1);

namespace App\Services\Tenants;

use App\Models\Platform;
use App\Models\PlatformTenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Pulls a platform's tenant feed into the local mirror (platform_tenants).
 *
 *  - Normal pass: only tenants changed since the stored watermark.
 *  - Full pass (nightly / on demand): everything; tenants the platform no longer returns are marked removed (history kept).
 *
 * One pass per platform at a time (lock). The watermark moves only after a pass finished without error, so a failed
 * pass is simply repeated and the last good mirror stays in place. A failure is recorded on the platform in plain
 * language and rethrown as {@see PlatformFeedException} for the caller to show.
 *
 * Marking tenants "removed" is the one destructive-looking step (it moves owners to the cancelled group), so a full pass
 * that would remove an implausible share of the mirror is refused instead of applied: a platform that answers with an
 * empty or truncated list because of its own bug must not make every customer look cancelled.
 */
class TenantSyncService
{
    /** The watermark trails the pass start by this long, so a change made while a pass was running is never missed. */
    private const WATERMARK_SKEW_MINUTES = 5;

    /** The pass lock must outlive the longest job (see SyncPlatformJob::$timeout) but not by much, so a crash frees it soon. */
    public const LOCK_SECONDS = 660;

    /** A full pass may remove at most this share of the live tenants (and only if more than MIN_REMOVALS) without being confirmed. */
    private const MAX_REMOVED_SHARE = 0.5;

    private const MIN_REMOVALS_TO_JUDGE = 20;

    public function __construct(
        private readonly PlatformFeedClient $client,
        private readonly TenantContactSync $contacts,
    ) {}

    /**
     * `contacts` is null unless the platform keeps its owners in Contacts and that step ran; then it reports how many
     * owners were synced and how many tenants had no phone or email.
     *
     * @param  bool  $acceptRemovals  confirm a large removal that would otherwise be refused (platforms:sync --accept-removals)
     * @return array{created: int, updated: int, unchanged: int, skipped: int, removed: int, contacts: array{contacts: int, skipped: int}|null}
     *
     * @throws PlatformFeedException
     */
    public function sync(Platform $platform, bool $full = false, bool $acceptRemovals = false): array
    {
        $lock = Cache::lock('platform-sync:'.$platform->id, self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new PlatformFeedException('A sync of this platform is already running. Try again in a minute.');
        }

        try {
            $platform->forceFill(['last_sync_started_at' => now()])->save();

            try {
                $result = $this->run($platform, $full, $acceptRemovals);
                $result['contacts'] = $this->shouldSyncContacts($platform, $full, $result) ? $this->syncContacts($platform) : null;

                return $result;
            } catch (PlatformFeedException $e) {
                $platform->forceFill(['last_error' => Str::limit($e->getMessage(), 300, '')])->save();

                throw $e;
            }
        } finally {
            $lock->release();
        }
    }

    /** @return array{created: int, updated: int, unchanged: int, skipped: int, removed: int} */
    private function run(Platform $platform, bool $full, bool $acceptRemovals): array
    {
        $startedAt = now();
        $since = $full ? null : $platform->sync_cursor;
        $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'removed' => 0];

        /** @var array<string, true> $seen lower-cased ids the platform still has (returned OR sent malformed) in a full pass */
        $seen = [];

        foreach ($this->client->pages($platform, $since) as $page) {
            $counts['skipped'] += $page['skipped'];

            foreach ($page['items'] as $attributes) {
                $counts[$this->upsert($platform, $attributes, $startedAt)]++;   // created | updated | unchanged | skipped
                if ($full) {
                    $seen[mb_strtolower($attributes['external_id'])] = true;
                }
            }

            if ($full) {
                // A tenant the platform sent but we could not use is still THERE: never treat it as deleted.
                foreach ($page['skipped_ids'] as $id) {
                    $seen[mb_strtolower($id)] = true;
                }
            }
        }

        if ($full) {
            $counts['removed'] = $this->markGone($platform, $seen, $startedAt, $acceptRemovals);
        }

        $platform->forceFill([
            'sync_cursor' => $startedAt->clone()->subMinutes(self::WATERMARK_SKEW_MINUTES)->utc()->format('Y-m-d\TH:i:s\Z'),
            'last_synced_at' => now(),
            'last_error' => null,
            'tenant_count' => PlatformTenant::query()->where('platform_id', $platform->id)->stillThere()->count(),
        ]);
        if ($full) {
            $platform->last_full_sync_at = now();
        }
        $platform->save();

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return 'created'|'updated'|'unchanged'|'skipped'
     */
    private function upsert(Platform $platform, array $attributes, Carbon $startedAt): string
    {
        try {
            $tenant = PlatformTenant::query()
                ->where('platform_id', $platform->id)
                ->where('external_id', $attributes['external_id'])
                ->first();

            if ($tenant === null) {
                PlatformTenant::create($attributes + ['platform_id' => $platform->id, 'synced_at' => $startedAt]);

                return 'created';
            }

            $tenant->fill($attributes);
            if ($tenant->removed_remote_at !== null) {
                $tenant->removed_remote_at = null; // it came back
            }
            $changed = $tenant->isDirty();

            // Stamp when this tenant was last seen in a feed.
            $tenant->synced_at = $startedAt;
            $tenant->save();

            return $changed ? 'updated' : 'unchanged';
        } catch (QueryException $e) {
            // One value the database refuses must not stop every other tenant, nor repeat forever at the same item.
            report($e);

            return 'skipped';
        }
    }

    /**
     * A tenant a full pass did not return is gone from the platform: mark it (keep the row for history and the contact
     * link). Compared by id, not by timestamp, so two passes in the same second cannot confuse "returned" with "gone",
     * and case-insensitively, because the database's unique key on the id is case-insensitive too.
     *
     * Refused (nothing marked) when it would remove an implausible share of the live tenants: that is almost always a
     * broken or half-deployed feed, not a real mass cancellation.
     *
     * @param  array<string, true>  $seen
     *
     * @throws PlatformFeedException
     */
    private function markGone(Platform $platform, array $seen, Carbon $startedAt, bool $acceptRemovals): int
    {
        $live = PlatformTenant::query()->where('platform_id', $platform->id)->whereNull('removed_remote_at')
            ->pluck('external_id', 'id');

        $gone = $live->reject(fn (string $externalId): bool => isset($seen[mb_strtolower($externalId)]))->keys();

        if (! $acceptRemovals && $gone->isNotEmpty() && $this->removalLooksWrong($live->count(), $gone->count(), count($seen))) {
            throw new PlatformFeedException(
                'The platform returned '.number_format(count($seen)).' tenants but BlastIQ knows '.number_format($live->count())
                .', so it did not mark '.number_format($gone->count()).' as removed (that looks like a problem on the platform, not real cancellations). '
                .'Check the platform\'s feed. If they really are gone, an administrator can confirm with: php artisan platforms:sync --full --platform='.$platform->id.' --accept-removals'
            );
        }

        $removed = 0;
        foreach ($gone->chunk(500) as $chunk) {
            $removed += PlatformTenant::query()->whereIn('id', $chunk->all())->update(['removed_remote_at' => $startedAt]);
        }

        return $removed;
    }

    private function removalLooksWrong(int $live, int $gone, int $returned): bool
    {
        if ($returned === 0) {
            return true; // an empty feed for a platform that had tenants
        }

        return $gone > self::MIN_REMOVALS_TO_JUDGE && $gone > $live * self::MAX_REMOVED_SHARE;
    }

    /**
     * Owners go into Contacts only when the platform opted in AND something changed (or on a full pass, or the first time):
     * re-walking every tenant on every quiet 5-minute pass is needless work for a large platform.
     *
     * @param  array{created: int, updated: int, unchanged: int, skipped: int, removed: int}  $result
     */
    private function shouldSyncContacts(Platform $platform, bool $full, array $result): bool
    {
        if (! $platform->sync_contacts) {
            return false;
        }

        return $full || $platform->last_contacts_synced_at === null || ($result['created'] + $result['updated'] + $result['removed']) > 0;
    }

    /**
     * Opt-in per platform. A failure here must not undo a successful tenant sync: the mirror is already saved, so the
     * problem is recorded for the person to see and the next pass retries.
     *
     * @return array{contacts: int, skipped: int}|null
     */
    private function syncContacts(Platform $platform): ?array
    {
        if ($platform->owner === null) {
            // Whoever connected it was deleted; Contacts belong to a person, so there is nobody to put them under.
            $platform->forceFill(['last_error' => 'Tenants were synced, but the person who connected this platform no longer exists, so owners were not added to Contacts. Edit the platform to take it over.'])->save();

            return null;
        }

        try {
            $result = $this->contacts->syncPlatform($platform);
            $platform->forceFill(['last_contacts_synced_at' => now()])->save();

            return $result;
        } catch (\Throwable $e) {
            report($e);
            $platform->forceFill(['last_error' => 'Tenants were synced, but updating Contacts failed. It will be tried again on the next sync.'])->save();

            return null;
        }
    }
}
