<?php

declare(strict_types=1);

namespace App\Services\Tenants;

use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Platform;
use App\Models\PlatformTenant;
use App\Models\Scopes\OwnRecordsScope;
use App\Models\User;
use App\Services\ContactImportService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns tenant owners into Contacts and keeps them in Contact Groups, for messaging and for the opt-in automatic sync.
 *
 * Every lookup names the owning user explicitly and bypasses the per-user visibility scope: the scheduler has no
 * signed-in user, while a person pressing "Sync now" might be a restricted one, and neither must change which rows this
 * service touches.
 *
 * Two promises the automatic sync keeps:
 *  - it never brings back a Contact somebody deleted, and never reactivates an unsubscribed one;
 *  - it only rewrites groups IT created (marked with managed_platform_id + managed_key), never a group a person made.
 */
class TenantContactSync
{
    /** Group-name separator ("Estate · trial"). */
    private const SEP = ' · ';

    /** Largest batch for one membership INSERT/DELETE (MySQL allows at most 65,535 bound parameters per statement). */
    private const MEMBERSHIP_CHUNK = 1000;

    /** Where the tenant details live inside a Contact's custom fields (namespaced so an imported "tenants" column is never touched). */
    public const CUSTOM_FIELD = 'blastiq_tenants';

    public function __construct(private readonly ContactImportService $phones) {}

    /**
     * The tenant owner as a Contact belonging to $owner, or null when the tenant has neither a usable phone nor an email,
     * or when the matching Contact was deleted and $reviveDeleted is false.
     *
     * Existing details are kept: a name or number someone already stored is never overwritten, and an unsubscribed
     * (inactive) Contact is never reactivated.
     *
     * @param  bool  $linkTenant  record the Contact on the tenant (only the platform sync does; a person messaging a selection must not re-point it)
     * @param  bool  $reviveDeleted  bring back a soft-deleted match (an explicit "message these" may; the automatic sync must not)
     */
    public function upsertOwner(PlatformTenant $tenant, User $owner, bool $linkTenant = true, bool $reviveDeleted = false): ?Contact
    {
        $phone = filled($tenant->owner_phone) ? $this->phones->normalizePhone((string) $tenant->owner_phone) : null;
        $email = filled($tenant->owner_email) ? Str::lower(trim((string) $tenant->owner_email)) : null;

        if ($phone === null && $email === null) {
            return null;
        }

        $contact = $this->find($owner, $phone, $email);
        if ($contact !== null && $contact->trashed()) {
            if (! $reviveDeleted) {
                return null; // somebody deleted this Contact on purpose; an automatic sync does not undo that
            }
            $contact->restore();
        }
        $contact ??= new Contact(['user_id' => $owner->id, 'is_active' => true]);

        if (blank($contact->name)) {
            $contact->name = Str::limit((string) ($tenant->owner_name ?: $tenant->name), 120, '');
        }
        if (blank($contact->phone) && $phone !== null) {
            $contact->phone = $phone;
        }
        if (blank($contact->email) && $email !== null) {
            $contact->email = $email;
        }

        $tenant->loadMissing('platform:id,name,slug');
        $custom = (array) ($contact->custom_fields ?? []);
        $entries = is_array($custom[self::CUSTOM_FIELD] ?? null) ? $custom[self::CUSTOM_FIELD] : [];
        // One entry per tenant (an owner can run several), so nothing the person or another sync stored is lost.
        $entries[$tenant->platform->slug.':'.$tenant->external_id] = [
            'platform' => $tenant->platform->name,
            'tenant' => $tenant->name,
            'plan' => $tenant->plan,
            'status' => $tenant->effectiveStatus(),
        ];
        $custom[self::CUSTOM_FIELD] = $entries;
        $contact->custom_fields = $custom;
        $contact->save();

        // Only the platform sync links a tenant to its owner's Contact; a person messaging a selection must not
        // re-point that link at their own copy of the Contact.
        if ($linkTenant && $tenant->contact_id !== $contact->id) {
            $tenant->forceFill(['contact_id' => $contact->id])->save();
        }

        return $contact;
    }

    /**
     * A NEW group for one "Message these" action. Never reuses an existing group by name: a draft or scheduled campaign
     * may already point at one, and its audience must not change under it.
     */
    public function createMessageGroup(User $owner, string $name, ?string $description = null): ContactGroup
    {
        return ContactGroup::create(['user_id' => $owner->id, 'name' => Str::limit($name, 200, ''), 'description' => $description, 'contact_count' => 0]);
    }

    /**
     * Make the group contain exactly these contacts.
     *
     * @param  Collection<int, Contact>  $contacts
     */
    public function replaceMembers(ContactGroup $group, Collection $contacts): void
    {
        $this->replaceMemberIds($group, $contacts->pluck('id')->all());
    }

    /**
     * Keep a platform's owners in Contacts and in the automatic groups "{Platform} · all" and "{Platform} · {status}".
     * A cancelled or removed tenant moves to the "cancelled" group; nothing is ever deleted.
     *
     * @return array{contacts: int, skipped: int}
     */
    public function syncPlatform(Platform $platform): array
    {
        $owner = $platform->owner;
        if ($owner === null) {
            return ['contacts' => 0, 'skipped' => 0];
        }

        $all = [];
        $byStatus = [];
        $skipped = 0;

        PlatformTenant::query()->where('platform_id', $platform->id)->with('platform:id,name,slug')
            ->chunkById(500, function ($tenants) use ($owner, &$all, &$byStatus, &$skipped): void {
                foreach ($tenants as $tenant) {
                    $contact = $this->upsertOwner($tenant, $owner);
                    if ($contact === null) {
                        $skipped++;

                        continue;
                    }
                    $all[$contact->id] = $contact->id;
                    $byStatus[$tenant->effectiveStatus()][$contact->id] = $contact->id;
                }
            });

        $description = 'Managed automatically by the '.$platform->name.' sync; changes made here are overwritten.';
        $this->replaceMemberIds($this->managedGroup($owner, $platform, 'all', $platform->name.self::SEP.'all', $description), array_values($all));

        foreach ([...PlatformTenant::STATUSES, PlatformTenant::STATUS_UNKNOWN] as $status) {
            $members = array_values($byStatus[$status] ?? []);
            $existing = $this->findManaged($owner, $platform, $status);

            // Do not create empty groups for statuses nobody has; but empty an existing one so people who left it are removed.
            if ($members !== [] || $existing !== null) {
                $group = $existing ?? $this->managedGroup($owner, $platform, $status, $platform->name.self::SEP.$status, $description);
                $this->renameIfNeeded($group, $platform->name.self::SEP.$status);
                $this->replaceMemberIds($group, $members);
            }
        }

        // Distinct contacts (an owner with three tenants is one contact), not tenants.
        return ['contacts' => count($all), 'skipped' => $skipped];
    }

    /** A group the sync owns, found by platform id + key (never by name), created or revived on demand and kept under the platform's current name. */
    private function managedGroup(User $owner, Platform $platform, string $key, string $name, string $description): ContactGroup
    {
        $group = $this->findManaged($owner, $platform, $key, withTrashed: true);

        if ($group === null) {
            return ContactGroup::create([
                'user_id' => $owner->id, 'managed_platform_id' => $platform->id, 'managed_key' => $key,
                'name' => Str::limit($name, 200, ''), 'description' => $description, 'contact_count' => 0,
            ]);
        }
        if ($group->trashed()) {
            $group->restore();
        }
        $this->renameIfNeeded($group, $name);

        return $group;
    }

    private function findManaged(User $owner, Platform $platform, string $key, bool $withTrashed = false): ?ContactGroup
    {
        $query = ContactGroup::query()->withoutGlobalScope(OwnRecordsScope::class)
            ->where('user_id', $owner->id)->where('managed_platform_id', $platform->id)->where('managed_key', $key);

        return ($withTrashed ? $query->withTrashed() : $query)->first();
    }

    private function renameIfNeeded(ContactGroup $group, string $name): void
    {
        $name = Str::limit($name, 200, '');
        if ($group->name !== $name) {
            $group->forceFill(['name' => $name])->save();
        }
    }

    /**
     * Exact membership, applied as a difference in bounded batches (a single sync() with tens of thousands of ids would
     * exceed MySQL's bound-parameter limit).
     *
     * @param  list<int>  $contactIds
     */
    private function replaceMemberIds(ContactGroup $group, array $contactIds): void
    {
        $current = DB::table('contact_group')->where('group_id', $group->id)->pluck('contact_id')->map(fn ($id): int => (int) $id)->all();

        $toAttach = array_values(array_diff($contactIds, $current));
        $toDetach = array_values(array_diff($current, $contactIds));

        foreach (array_chunk($toDetach, self::MEMBERSHIP_CHUNK) as $chunk) {
            DB::table('contact_group')->where('group_id', $group->id)->whereIn('contact_id', $chunk)->delete();
        }
        foreach (array_chunk($toAttach, self::MEMBERSHIP_CHUNK) as $chunk) {
            DB::table('contact_group')->insert(array_map(fn (int $id): array => ['group_id' => $group->id, 'contact_id' => $id], $chunk));
        }

        $group->forceFill(['contact_count' => count(array_unique($contactIds))])->save();
    }

    private function find(User $owner, ?string $phone, ?string $email): ?Contact
    {
        $base = fn () => Contact::withTrashed()->withoutGlobalScope(OwnRecordsScope::class)->where('user_id', $owner->id);

        if ($phone !== null && ($byPhone = $base()->where('phone', $phone)->first()) !== null) {
            return $byPhone;
        }
        if ($email !== null) {
            return $base()->where('email', $email)->first();
        }

        return null;
    }
}
