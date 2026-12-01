<?php

declare(strict_types=1);

namespace Tests\Feature\Tenants;

use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Platform;
use App\Models\PlatformTenant;
use App\Models\User;
use App\Services\Tenants\TenantContactSync;
use App\Services\Tenants\TenantSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TenantContactSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Platform $platform;

    private TenantContactSync $sync;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['is_active' => true]);
        $this->platform = Platform::factory()->create(['user_id' => $this->owner->id, 'name' => 'Estate', 'slug' => 'estate', 'base_url' => 'https://estate.example.com']);
        $this->sync = app(TenantContactSync::class);
    }

    private function tenant(array $over = []): PlatformTenant
    {
        return PlatformTenant::factory()->create(array_merge(['platform_id' => $this->platform->id], $over));
    }

    private function groupNames(): array
    {
        return ContactGroup::withTrashed()->orderBy('name')->pluck('name')->all();
    }

    private function members(string $name): array
    {
        $group = ContactGroup::where('name', $name)->first();

        return $group ? $group->contacts()->withoutGlobalScopes()->pluck('contacts.id')->sort()->values()->all() : [];
    }

    // ───── upsertOwner ─────

    public function test_an_owner_becomes_a_contact_with_a_normalised_phone_and_the_tenant_recorded(): void
    {
        $t = $this->tenant(['name' => 'Palm Estate', 'owner_name' => 'Ada Obi', 'owner_phone' => '0801 234 5678', 'owner_email' => 'ADA@Palm.test', 'plan' => 'Pro', 'status' => 'trial']);

        $contact = $this->sync->upsertOwner($t, $this->owner);

        $this->assertSame($this->owner->id, $contact->user_id);
        $this->assertSame('2348012345678', $contact->phone);
        $this->assertSame('ada@palm.test', $contact->email);
        $this->assertSame('Ada Obi', $contact->name);
        $this->assertTrue($contact->is_active);
        $this->assertSame('Palm Estate', $contact->custom_fields['blastiq_tenants']['estate:'.$t->external_id]['tenant']);
        $this->assertSame('trial', $contact->custom_fields['blastiq_tenants']['estate:'.$t->external_id]['status']);
        $this->assertSame($contact->id, $t->fresh()->contact_id);
    }

    public function test_a_tenant_with_no_phone_and_no_email_gives_no_contact(): void
    {
        $t = $this->tenant(['owner_phone' => null, 'owner_email' => null]);
        $bad = $this->tenant(['owner_phone' => '12', 'owner_email' => null]);   // not a valid number

        $this->assertNull($this->sync->upsertOwner($t, $this->owner));
        $this->assertNull($this->sync->upsertOwner($bad, $this->owner));
        $this->assertSame(0, Contact::count());
    }

    public function test_an_email_only_owner_is_still_reachable(): void
    {
        $t = $this->tenant(['owner_phone' => null, 'owner_email' => 'only@email.test']);

        $contact = $this->sync->upsertOwner($t, $this->owner);

        $this->assertNull($contact->phone);
        $this->assertSame('only@email.test', $contact->email);
    }

    public function test_an_existing_contact_is_matched_by_phone_then_email_and_its_details_are_kept(): void
    {
        $byPhone = Contact::create(['user_id' => $this->owner->id, 'phone' => '2348012345678', 'name' => 'My Own Name', 'email' => 'mine@x.test', 'is_active' => true,
            'custom_fields' => ['company' => 'Acme']]);
        $t = $this->tenant(['owner_name' => 'Platform Name', 'owner_phone' => '+234 801 234 5678', 'owner_email' => 'other@x.test']);

        $contact = $this->sync->upsertOwner($t, $this->owner);

        $this->assertSame($byPhone->id, $contact->id);
        $this->assertSame('My Own Name', $contact->name);            // never overwritten
        $this->assertSame('mine@x.test', $contact->email);
        $this->assertSame('Acme', $contact->custom_fields['company']);   // other custom fields survive the merge
        $this->assertArrayHasKey('blastiq_tenants', $contact->custom_fields);

        $byEmail = Contact::create(['user_id' => $this->owner->id, 'phone' => null, 'name' => '', 'email' => 'find@me.test', 'is_active' => true]);
        $t2 = $this->tenant(['owner_name' => 'Found Person', 'owner_phone' => '08077777777', 'owner_email' => 'find@me.test']);

        $found = $this->sync->upsertOwner($t2, $this->owner);

        $this->assertSame($byEmail->id, $found->id);
        $this->assertSame('Found Person', $found->name);             // blank name is filled
        $this->assertSame('2348077777777', $found->phone);           // blank phone is filled
    }

    public function test_one_owner_with_several_tenants_keeps_one_contact_and_all_entries(): void
    {
        $a = $this->tenant(['owner_phone' => '08011112222', 'name' => 'Estate A']);
        $b = $this->tenant(['owner_phone' => '08011112222', 'name' => 'Estate B']);

        $c1 = $this->sync->upsertOwner($a, $this->owner);
        $c2 = $this->sync->upsertOwner($b, $this->owner);

        $this->assertSame($c1->id, $c2->id);
        $this->assertSame(1, Contact::count());
        $this->assertCount(2, $c2->fresh()->custom_fields['blastiq_tenants']);
    }

    public function test_the_automatic_sync_does_not_bring_back_a_deleted_contact_but_an_explicit_request_may(): void
    {
        $gone = Contact::create(['user_id' => $this->owner->id, 'phone' => '2348012345678', 'name' => 'Ghost', 'is_active' => true]);
        $gone->delete();
        $t = $this->tenant(['owner_phone' => '08012345678']);

        // Automatic sync: somebody deleted it on purpose, so it stays deleted (and no duplicate row is attempted).
        $this->assertNull($this->sync->upsertOwner($t, $this->owner));
        $this->assertTrue($gone->fresh()->trashed());
        $this->assertSame(1, Contact::withTrashed()->count());

        // "Message these" is an explicit request: revive instead of crashing on the unique index.
        $contact = $this->sync->upsertOwner($t, $this->owner, reviveDeleted: true);
        $this->assertSame($gone->id, $contact->id);
        $this->assertFalse($contact->fresh()->trashed());
        $this->assertSame(1, Contact::withTrashed()->count());
    }

    public function test_an_unsubscribed_contact_is_never_reactivated(): void
    {
        $quiet = Contact::create(['user_id' => $this->owner->id, 'phone' => '2348012345678', 'name' => 'Opted Out', 'is_active' => false]);

        $contact = $this->sync->upsertOwner($this->tenant(['owner_phone' => '08012345678']), $this->owner);

        $this->assertSame($quiet->id, $contact->id);
        $this->assertFalse($contact->fresh()->is_active);
    }

    public function test_contacts_are_never_mixed_between_owners(): void
    {
        $other = User::factory()->create(['is_active' => true]);
        $theirs = Contact::create(['user_id' => $other->id, 'phone' => '2348012345678', 'name' => 'Theirs', 'is_active' => true]);

        $mine = $this->sync->upsertOwner($this->tenant(['owner_phone' => '08012345678']), $this->owner);

        $this->assertNotSame($theirs->id, $mine->id);
        $this->assertSame('Theirs', $theirs->fresh()->name);
        $this->assertSame(2, Contact::count());
    }

    public function test_it_works_for_a_restricted_signed_in_user_who_is_not_the_owner(): void
    {
        $restricted = User::factory()->create(['is_active' => true, 'restrict_to_own' => true]);
        $this->actingAs($restricted);
        $this->tenant(['owner_phone' => '08012345678']);

        $result = $this->sync->syncPlatform($this->platform);

        $this->assertSame(['contacts' => 1, 'skipped' => 0], $result);
        $this->assertSame($this->owner->id, Contact::withoutGlobalScopes()->first()->user_id);              // owned by the platform's owner, whoever pressed the button
        $this->assertSame($this->owner->id, ContactGroup::withoutGlobalScopes()->where('managed_key', 'all')->first()->user_id);
        $this->sync->syncPlatform($this->platform);                                   // and found again, not duplicated
        $this->assertSame(1, ContactGroup::withoutGlobalScopes()->where('managed_key', 'all')->count());
    }

    // ───── groups ─────

    public function test_message_groups_are_always_new_and_membership_is_replaced_exactly(): void
    {
        $a = $this->sync->upsertOwner($this->tenant(['owner_phone' => '08011111111']), $this->owner);
        $b = $this->sync->upsertOwner($this->tenant(['owner_phone' => '08022222222']), $this->owner);

        $first = $this->sync->createMessageGroup($this->owner, 'Tenants · Estate · trial');
        $second = $this->sync->createMessageGroup($this->owner, 'Tenants · Estate · trial');   // same name on purpose

        $this->assertNotSame($first->id, $second->id);                  // never reuses a group a campaign may point at
        $this->assertNull($first->managed_key);

        $this->sync->replaceMembers($first, collect([$a, $b]));
        $this->assertSame(2, $first->fresh()->contact_count);
        $this->sync->replaceMembers($first, collect([$b]));
        $this->assertSame([$b->id], $first->contacts()->withoutGlobalScopes()->pluck('contacts.id')->all());
        $this->assertSame(1, $first->fresh()->contact_count);
        $this->assertSame([], $second->contacts()->withoutGlobalScopes()->pluck('contacts.id')->all());   // the other group is untouched
    }

    public function test_membership_changes_are_applied_in_bounded_batches(): void
    {
        $rows = [];
        for ($i = 1; $i <= 2300; $i++) {
            $rows[] = ['user_id' => $this->owner->id, 'phone' => '2349'.str_pad((string) $i, 9, '0', STR_PAD_LEFT), 'name' => "C$i", 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            Contact::insert($chunk);
        }
        $ids = Contact::pluck('id')->all();
        $group = $this->sync->createMessageGroup($this->owner, 'Big');

        $this->sync->replaceMembers($group, Contact::all());
        $this->assertSame(2300, \DB::table('contact_group')->where('group_id', $group->id)->count());
        $this->assertSame(2300, $group->fresh()->contact_count);

        $this->sync->replaceMembers($group, Contact::whereIn('id', array_slice($ids, 0, 1200))->get());
        $this->assertSame(1200, \DB::table('contact_group')->where('group_id', $group->id)->count());
    }

    // ───── automatic sync (stage 3) ─────

    public function test_syncing_a_platform_creates_contacts_and_status_groups_and_skips_unreachable_tenants(): void
    {
        $this->tenant(['status' => 'active', 'owner_phone' => '08011111111']);
        $this->tenant(['status' => 'trial', 'owner_phone' => '08022222222']);
        $this->tenant(['status' => 'trial', 'owner_phone' => null, 'owner_email' => null]);   // unreachable
        $this->tenant(['status' => 'cancelled', 'owner_phone' => '08033333333']);

        $result = $this->sync->syncPlatform($this->platform);

        $this->assertSame(['contacts' => 3, 'skipped' => 1], $result);
        $this->assertSame(3, Contact::count());
        $this->assertEqualsCanonicalizing(['Estate · active', 'Estate · all', 'Estate · cancelled', 'Estate · trial'], $this->groupNames());
        $this->assertCount(3, $this->members('Estate · all'));
        $this->assertCount(1, $this->members('Estate · trial'));
        $this->assertSame(3, ContactGroup::firstWhere('name', 'Estate · all')->contact_count);
        $this->assertStringContainsString('Managed automatically', (string) ContactGroup::firstWhere('name', 'Estate · all')->description);
    }

    public function test_a_status_change_moves_the_owner_between_groups(): void
    {
        $t = $this->tenant(['status' => 'trial', 'owner_phone' => '08011111111']);
        $this->sync->syncPlatform($this->platform);
        $contactId = $t->fresh()->contact_id;
        $this->assertSame([$contactId], $this->members('Estate · trial'));

        $t->update(['status' => 'active']);
        $this->sync->syncPlatform($this->platform);

        $this->assertSame([$contactId], $this->members('Estate · active'));
        $this->assertSame([], $this->members('Estate · trial'));     // left the old group; the group itself is kept
    }

    public function test_cancelled_and_removed_tenants_go_to_the_cancelled_group_and_contacts_are_kept(): void
    {
        $gone = $this->tenant(['status' => 'active', 'owner_phone' => '08011111111', 'removed_remote_at' => now()]);
        $this->sync->syncPlatform($this->platform);

        $this->assertSame([$gone->fresh()->contact_id], $this->members('Estate · cancelled'));
        $this->assertSame([], $this->members('Estate · active'));
        $this->assertSame(1, Contact::count());                       // never deleted
    }

    public function test_the_sync_is_idempotent(): void
    {
        $this->tenant(['status' => 'active', 'owner_phone' => '08011111111']);

        $this->sync->syncPlatform($this->platform);
        $first = [Contact::count(), ContactGroup::count(), \DB::table('contact_group')->count()];
        $this->sync->syncPlatform($this->platform);

        $this->assertSame($first, [Contact::count(), ContactGroup::count(), \DB::table('contact_group')->count()]);
    }

    public function test_the_feed_sync_only_touches_contacts_when_the_platform_opted_in(): void
    {
        $feed = fn () => Http::fake(['estate.example.com/*' => Http::response(['data' => [
            ['id' => 1, 'name' => 'Palm', 'status' => 'active', 'owner' => ['name' => 'Ada', 'phone' => '08011111111']],
        ], 'next_cursor' => null])]);

        $feed();
        $off = app(TenantSyncService::class)->sync($this->platform->fresh());
        $this->assertNull($off['contacts']);
        $this->assertSame(0, Contact::count());

        Http::swap(new HttpFactory);
        $feed();
        $this->platform->update(['sync_contacts' => true]);
        $on = app(TenantSyncService::class)->sync($this->platform->fresh(), full: true);

        $this->assertSame(['contacts' => 1, 'skipped' => 0], $on['contacts']);
        $this->assertSame(1, Contact::count());
        $this->assertSame(['Estate · active', 'Estate · all'], $this->groupNames());
    }

    public function test_a_contacts_failure_does_not_undo_the_tenant_sync(): void
    {
        $this->platform->update(['sync_contacts' => true]);
        Http::fake(['estate.example.com/*' => Http::response(['data' => [['id' => 1, 'name' => 'Palm', 'status' => 'active', 'owner' => ['phone' => '08011111111']]], 'next_cursor' => null])]);
        $this->app->bind(TenantContactSync::class, fn () => new class(app(\App\Services\ContactImportService::class)) extends TenantContactSync
        {
            public function syncPlatform(Platform $platform): array
            {
                throw new \RuntimeException('boom');
            }
        });

        $result = app(TenantSyncService::class)->sync($this->platform->fresh());

        $this->assertNull($result['contacts']);
        $this->assertSame(1, PlatformTenant::where('platform_id', $this->platform->id)->count());      // mirror saved
        $this->assertStringContainsString('updating Contacts failed', (string) $this->platform->fresh()->last_error);
    }
}
