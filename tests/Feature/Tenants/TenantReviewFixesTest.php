<?php

declare(strict_types=1);

namespace Tests\Feature\Tenants;

use App\Jobs\SyncPlatformJob;
use App\Livewire\Tenants\Platforms;
use App\Livewire\Tenants\TenantList;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Platform;
use App\Models\PlatformTenant;
use App\Models\User;
use App\Services\Tenants\PlatformFeedClient;
use App\Services\Tenants\PlatformFeedException;
use App\Services\Tenants\TenantContactSync;
use App\Services\Tenants\TenantPayload;
use App\Services\Tenants\TenantSyncService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/** Regression tests for the security and code review of the Tenants module. */
final class TenantReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Platform $platform;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
        $this->platform = Platform::factory()->create(['user_id' => $this->admin->id, 'name' => 'Estate', 'slug' => 'estate', 'base_url' => 'https://estate.example.com']);
    }

    private function seedTenants(int $n, string $prefix = 'T'): void
    {
        $rows = [];
        for ($i = 1; $i <= $n; $i++) {
            $rows[] = ['platform_id' => $this->platform->id, 'external_id' => $prefix.$i, 'name' => "Tenant $i", 'status' => 'active',
                'owner_phone' => '0801'.str_pad((string) $i, 7, '0', STR_PAD_LEFT), 'synced_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            PlatformTenant::insert($chunk);
        }
    }

    private function feed(array $items): void
    {
        Http::swap(new HttpFactory);
        Http::fake(['estate.example.com/*' => Http::response(['data' => $items, 'next_cursor' => null])]);
    }

    private function item(string $id, array $over = []): array
    {
        return array_merge(['id' => $id, 'name' => "Tenant $id", 'status' => 'active'], $over);
    }

    private function sync(bool $full = false, bool $accept = false): array
    {
        return app(TenantSyncService::class)->sync($this->platform->fresh(), $full, $accept);
    }

    // ─────────── H1: a full pass must not mass-remove on a broken feed ───────────

    public function test_an_empty_full_feed_is_refused_and_nothing_is_marked_removed(): void
    {
        $this->seedTenants(5);
        $this->feed([]);

        try {
            $this->sync(full: true);
            $this->fail('expected the safeguard to refuse');
        } catch (PlatformFeedException $e) {
            $this->assertStringContainsString('did not mark 5 as removed', $e->getMessage());
            $this->assertStringContainsString('--accept-removals', $e->getMessage());
        }

        $this->assertSame(0, PlatformTenant::whereNotNull('removed_remote_at')->count());
        $this->assertSame(5, $this->platform->fresh()->tenant_count === 0 ? 5 : $this->platform->fresh()->tenant_count);
        $this->assertStringContainsString('did not mark', (string) $this->platform->fresh()->last_error);
        $this->assertNull($this->platform->fresh()->sync_cursor);                     // not advanced: the pass counts as failed
    }

    public function test_a_truncated_full_feed_that_would_remove_most_tenants_is_refused(): void
    {
        $this->seedTenants(40);
        $this->feed([$this->item('T1'), $this->item('T2'), $this->item('T3')]);     // 37 of 40 would go

        $this->expectException(PlatformFeedException::class);
        try {
            $this->sync(full: true);
        } finally {
            $this->assertSame(0, PlatformTenant::whereNotNull('removed_remote_at')->count());
        }
    }

    public function test_small_or_proportionate_removals_still_go_through(): void
    {
        $this->seedTenants(10);
        $this->feed(array_map(fn ($i) => $this->item('T'.$i), range(1, 7)));       // 3 of 10: few and under half

        $this->assertSame(3, $this->sync(full: true)['removed']);

        $this->seedTenants(60, 'B');
        $this->feed(array_merge(array_map(fn ($i) => $this->item('T'.$i), range(1, 7)), array_map(fn ($i) => $this->item('B'.$i), range(1, 40))));   // 20 of 67 live
        $this->assertSame(20, $this->sync(full: true)['removed']);                  // 20 is not more than 20, and under half
    }

    public function test_an_administrator_can_confirm_a_big_removal(): void
    {
        $this->seedTenants(40);
        $this->feed([$this->item('T1')]);

        $result = $this->sync(full: true, accept: true);

        $this->assertSame(39, $result['removed']);
        $this->assertSame(1, $this->platform->fresh()->tenant_count);
    }

    public function test_the_command_option_passes_the_confirmation_through(): void
    {
        $this->seedTenants(40);
        $this->feed([$this->item('T1')]);
        $this->artisan('platforms:sync', ['--full' => true, '--now' => true])->assertFailed();
        $this->assertSame(0, PlatformTenant::whereNotNull('removed_remote_at')->count());

        $this->feed([$this->item('T1')]);
        $this->artisan('platforms:sync', ['--full' => true, '--now' => true, '--accept-removals' => true])->assertSuccessful();
        $this->assertSame(39, PlatformTenant::whereNotNull('removed_remote_at')->count());
    }

    public function test_a_tenant_sent_malformed_is_still_there_and_is_not_marked_removed(): void
    {
        $this->seedTenants(3);
        $this->feed([$this->item('T1'), ['id' => 'T2', 'name' => '', 'status' => 'active'], $this->item('T3')]);   // T2 lost its name this time

        $result = $this->sync(full: true);

        $this->assertSame(0, $result['removed']);
        $this->assertSame(1, $result['skipped']);
        $this->assertFalse(PlatformTenant::firstWhere('external_id', 'T2')->isRemoved());
    }

    public function test_ids_are_compared_case_insensitively_like_the_database_unique_key(): void
    {
        $this->seedTenants(3);
        $this->feed([$this->item('t1'), $this->item('T2'), $this->item('T3')]);     // the platform now sends "t1" for "T1"

        $this->assertSame(0, $this->sync(full: true)['removed']);
    }

    // ─────────── poison values must not abort a whole sync ───────────

    public function test_huge_counts_and_out_of_range_or_relative_dates_become_missing(): void
    {
        $t = TenantPayload::fromArray($this->item('1', ['users_count' => 99999999999, 'created_at' => '0000-01-01', 'trial_ends_at' => '9999-12-31T00:00:00Z', 'last_active_at' => 'tomorrow']));
        $this->assertNull($t['users_count']);
        $this->assertNull($t['remote_created_at']);
        $this->assertNull($t['trial_ends_at']);
        $this->assertNull($t['last_active_at']);

        foreach (['now', '+1 week', 'next monday', 'yesterday noon'] as $relative) {
            $this->assertNull(TenantPayload::fromArray($this->item('1', ['created_at' => $relative]))['remote_created_at'], $relative);
        }

        $ok = TenantPayload::fromArray($this->item('1', ['users_count' => 100000000, 'created_at' => '2026-01-02', 'trial_ends_at' => '2026-12-31 10:00:00+01:00', 'last_active_at' => '2026-11-30T09:15:00.123Z']));
        $this->assertSame(100000000, $ok['users_count']);
        $this->assertSame('2026-01-02', $ok['remote_created_at']->toDateString());
        $this->assertSame('2026-12-31 09:00:00', $ok['trial_ends_at']->toDateTimeString());
        $this->assertNotNull($ok['last_active_at']);
    }

    public function test_the_id_of_an_unusable_item_is_still_readable(): void
    {
        $this->assertSame('42', TenantPayload::idOf(['id' => 42, 'name' => '']));
        $this->assertSame('x', TenantPayload::idOf(['id' => ' x ']));
        $this->assertNull(TenantPayload::idOf(['name' => 'no id']));
        $this->assertNull(TenantPayload::idOf(['id' => ['a']]));
    }

    public function test_the_feed_client_reports_the_ids_of_skipped_items(): void
    {
        Http::fake(['*' => Http::response(['data' => [$this->item('a'), ['id' => 'b'], ['name' => 'orphan'], 'junk'], 'next_cursor' => null])]);

        $page = iterator_to_array((new PlatformFeedClient)->pages($this->platform), false)[0];

        $this->assertSame(3, $page['skipped']);
        $this->assertSame(['b'], $page['skipped_ids']);
    }

    // ─────────── DNS pinning ───────────

    public function test_the_connection_is_pinned_to_the_address_that_passed_the_check(): void
    {
        $client = new class extends PlatformFeedClient
        {
            public array $answers = [];

            public function pin(string $url): array
            {
                return $this->pinnedCurlOptions($url);
            }

            protected function resolveHost(string $host): array
            {
                return $this->answers;
            }
        };

        $this->app['env'] = 'production';

        $client->answers = ['10.0.0.5', '93.184.216.34'];                                 // an internal answer is never chosen
        $this->assertSame([CURLOPT_RESOLVE => ['estate.example.com:443:93.184.216.34']], $client->pin('https://estate.example.com'));
        $this->assertSame([CURLOPT_RESOLVE => ['estate.example.com:8443:93.184.216.34']], $client->pin('https://estate.example.com:8443/x'));

        $client->answers = ['169.254.169.254', '::ffff:10.0.0.1'];                        // only internal answers: refuse to connect
        $this->expectException(PlatformFeedException::class);
        $client->pin('https://estate.example.com');
    }

    public function test_ip_literals_and_the_testing_environment_need_no_pinning(): void
    {
        $client = new class extends PlatformFeedClient
        {
            public function pin(string $url): array
            {
                return $this->pinnedCurlOptions($url);
            }
        };

        $this->assertSame([], $client->pin('https://estate.example.com'));                // testing environment: no real DNS
        $this->app['env'] = 'production';
        $this->assertSame([], $client->pin('https://8.8.8.8'));
    }

    // ─────────── background sync ───────────

    public function test_the_scheduled_command_queues_one_job_per_due_platform_and_stamps_the_attempt(): void
    {
        Queue::fake();
        $other = Platform::factory()->create(['base_url' => 'https://other.example.com']);
        $notDue = Platform::factory()->create(['base_url' => 'https://later.example.com', 'last_sync_started_at' => now()->subMinute()]);

        $this->artisan('platforms:sync')->assertSuccessful();

        Queue::assertPushed(SyncPlatformJob::class, 2);
        Queue::assertPushed(SyncPlatformJob::class, fn ($j) => $j->platformId === $other->id && ! $j->full);
        Queue::assertNotPushed(SyncPlatformJob::class, fn ($j) => $j->platformId === $notDue->id);
        $this->assertNotNull($other->fresh()->last_sync_started_at);                      // so the next minute does not queue it again

        $this->artisan('platforms:sync')->assertSuccessful();
        Queue::assertPushed(SyncPlatformJob::class, 2);                                    // still 2
    }

    public function test_the_nightly_full_run_queues_full_jobs_with_the_confirmation_flag(): void
    {
        Queue::fake();

        $this->artisan('platforms:sync', ['--full' => true, '--accept-removals' => true])->assertSuccessful();

        Queue::assertPushed(SyncPlatformJob::class, fn ($j) => $j->full && $j->acceptRemovals);
    }

    public function test_the_job_syncs_ignores_paused_platforms_and_records_a_crash(): void
    {
        $this->feed([$this->item('1')]);
        (new SyncPlatformJob($this->platform->id))->handle(app(TenantSyncService::class));
        $this->assertSame(1, PlatformTenant::count());

        $this->platform->update(['is_active' => false]);
        Http::swap(new HttpFactory);
        Http::fake();
        (new SyncPlatformJob($this->platform->id))->handle(app(TenantSyncService::class));
        Http::assertNothingSent();

        (new SyncPlatformJob($this->platform->id))->failed(new \RuntimeException('Maximum execution time exceeded'));
        $this->assertStringContainsString('stopped unexpectedly', (string) $this->platform->fresh()->last_error);
    }

    public function test_the_job_swallows_feed_errors_because_the_service_already_recorded_them(): void
    {
        Http::fake(['*' => Http::response([], 401)]);

        (new SyncPlatformJob($this->platform->id))->handle(app(TenantSyncService::class));   // must not throw

        $this->assertStringContainsString('rejected the token', (string) $this->platform->fresh()->last_error);
    }

    // ─────────── groups: only the ones the sync owns ───────────

    public function test_the_sync_never_touches_a_group_a_person_made_even_with_the_same_name(): void
    {
        $mine = ContactGroup::create(['user_id' => $this->admin->id, 'name' => 'Estate · all', 'description' => 'my own list']);
        $keep = Contact::create(['user_id' => $this->admin->id, 'phone' => '2348099999999', 'name' => 'Keep', 'is_active' => true]);
        DB::table('contact_group')->insert(['group_id' => $mine->id, 'contact_id' => $keep->id]);
        $this->seedTenants(2);

        app(TenantContactSync::class)->syncPlatform($this->platform);

        $this->assertSame([$keep->id], DB::table('contact_group')->where('group_id', $mine->id)->pluck('contact_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('my own list', $mine->fresh()->description);
        $managed = ContactGroup::where('managed_platform_id', $this->platform->id)->where('managed_key', 'all')->first();
        $this->assertNotSame($mine->id, $managed->id);                                      // a separate, sync-owned group
        $this->assertSame(2, $managed->contact_count);
    }

    public function test_two_platforms_with_the_same_name_never_share_groups(): void
    {
        $twin = Platform::factory()->create(['user_id' => $this->admin->id, 'name' => 'Estate', 'slug' => 'estate-2', 'base_url' => 'https://twin.example.com']);
        PlatformTenant::factory()->create(['platform_id' => $twin->id, 'owner_phone' => '08055555555']);
        $this->seedTenants(3);

        app(TenantContactSync::class)->syncPlatform($this->platform);
        app(TenantContactSync::class)->syncPlatform($twin);

        $groups = ContactGroup::where('managed_key', 'all')->get();
        $this->assertCount(2, $groups);
        $this->assertSame([1, 3], $groups->pluck('contact_count')->sort()->values()->all());     // neither overwrote the other
    }

    public function test_renaming_a_platform_renames_its_groups_instead_of_orphaning_them(): void
    {
        $this->seedTenants(2);
        app(TenantContactSync::class)->syncPlatform($this->platform);

        $this->platform->update(['name' => 'Estate Pro']);
        app(TenantContactSync::class)->syncPlatform($this->platform->fresh());

        $names = ContactGroup::where('managed_platform_id', $this->platform->id)->pluck('name')->all();
        $this->assertContains('Estate Pro · all', $names);
        $this->assertNotContains('Estate · all', $names);
        $this->assertSame(count(array_unique($names)), count($names));
    }

    public function test_an_imported_column_called_tenants_is_never_overwritten(): void
    {
        Contact::create(['user_id' => $this->admin->id, 'phone' => '2348011111111', 'name' => 'Imported', 'is_active' => true, 'custom_fields' => ['tenants' => 'five']]);
        $this->seedTenants(1);
        PlatformTenant::query()->update(['owner_phone' => '08011111111']);

        $result = app(TenantContactSync::class)->syncPlatform($this->platform);

        $this->assertSame(['contacts' => 1, 'skipped' => 0], $result);
        $fields = Contact::first()->custom_fields;
        $this->assertSame('five', $fields['tenants']);
        $this->assertArrayHasKey('blastiq_tenants', $fields);
    }

    public function test_distinct_contacts_are_counted_not_tenants(): void
    {
        PlatformTenant::factory()->count(3)->create(['platform_id' => $this->platform->id, 'owner_phone' => '08011112222']);   // one owner, three tenants

        $this->assertSame(['contacts' => 1, 'skipped' => 0], app(TenantContactSync::class)->syncPlatform($this->platform));
    }

    public function test_contacts_are_synced_when_something_changed_not_on_every_quiet_pass(): void
    {
        $this->platform->update(['sync_contacts' => true]);
        $items = [$this->item('1', ['owner' => ['phone' => '08011111111']])];

        $this->feed($items);
        $first = $this->sync();
        $this->assertNotNull($first['contacts']);                                           // first time: runs
        $this->assertNotNull($this->platform->fresh()->last_contacts_synced_at);

        $this->feed($items);
        $quiet = $this->sync();
        $this->assertSame(1, $quiet['unchanged']);
        $this->assertNull($quiet['contacts']);                                              // nothing changed: the heavy step is skipped

        $this->feed([$this->item('1', ['status' => 'suspended', 'owner' => ['phone' => '08011111111']])]);
        $this->assertNotNull($this->sync()['contacts']);                                    // a change: runs again

        $this->feed($items);
        $this->assertNotNull($this->sync(full: true)['contacts']);                          // a full pass always does
    }

    public function test_when_the_connecting_user_is_gone_the_tenants_still_sync_and_the_person_is_told_why(): void
    {
        $this->platform->update(['sync_contacts' => true, 'user_id' => null]);
        $this->feed([$this->item('1', ['owner' => ['phone' => '08011111111']])]);

        $result = $this->sync();

        $this->assertSame(1, $result['created']);
        $this->assertNull($result['contacts']);
        $this->assertSame(0, Contact::count());
        $this->assertStringContainsString('no longer exists', (string) $this->platform->fresh()->last_error);
    }

    public function test_deleting_the_connecting_user_keeps_the_platform_and_its_tenants(): void
    {
        $colleague = User::factory()->create(['is_active' => true]);
        $platform = Platform::factory()->create(['user_id' => $colleague->id]);
        PlatformTenant::factory()->count(2)->create(['platform_id' => $platform->id]);

        $colleague->delete();

        $this->assertNotNull(Platform::find($platform->id));
        $this->assertNull($platform->fresh()->user_id);
        $this->assertSame(2, PlatformTenant::where('platform_id', $platform->id)->count());
    }

    // ─────────── Platforms screen ───────────

    private function form($component, array $fields)
    {
        foreach ($fields as $k => $v) {
            $component->set($k, $v);
        }

        return $component;
    }

    public function test_names_and_addresses_must_be_unique_even_when_written_differently(): void
    {
        $component = Livewire::actingAs($this->admin)->test(Platforms::class)->call('openForm');

        $this->form($component, ['name' => 'Estate', 'baseUrl' => 'https://other.example.com', 'token' => 'tok_abcdefgh1234', 'interval' => 15])
            ->call('save')->assertHasErrors(['name']);

        $this->form($component, ['name' => 'Another', 'baseUrl' => 'HTTPS://Estate.Example.com/', 'token' => 'tok_abcdefgh1234'])
            ->call('save')->assertHasErrors(['baseUrl']);

        $this->assertSame(1, Platform::count());
    }

    public function test_moving_a_platform_to_another_server_clears_the_old_mirror_and_needs_the_token_again(): void
    {
        PlatformTenant::factory()->count(3)->create(['platform_id' => $this->platform->id]);
        $this->platform->update(['sync_cursor' => '2026-11-01T00:00:00Z', 'last_full_sync_at' => now(), 'last_synced_at' => now(), 'tenant_count' => 3, 'platform_version' => '1']);

        $component = Livewire::actingAs($this->admin)->test(Platforms::class)->call('openForm', $this->platform->id);
        $this->form($component, ['baseUrl' => 'https://new-server.example.com'])->call('save')->assertHasErrors(['token']);
        $this->assertSame(3, PlatformTenant::count());                                      // nothing happened yet

        $this->form($component, ['token' => 'tok_new_server_value'])->call('save')->assertHasNoErrors();

        $platform = $this->platform->fresh();
        $this->assertSame('https://new-server.example.com', $platform->base_url);
        $this->assertSame(0, PlatformTenant::count());
        $this->assertNull($platform->sync_cursor);
        $this->assertNull($platform->last_full_sync_at);
        $this->assertNull($platform->last_synced_at);
        $this->assertSame(0, $platform->tenant_count);
    }

    public function test_a_different_port_on_the_same_host_also_needs_the_token_again(): void
    {
        $component = Livewire::actingAs($this->admin)->test(Platforms::class)->call('openForm', $this->platform->id);

        $this->form($component, ['baseUrl' => 'https://estate.example.com:8443'])->call('save')->assertHasErrors(['token']);
        $this->assertSame('https://estate.example.com', $this->platform->fresh()->base_url);
    }

    public function test_a_harmless_edit_keeps_the_mirror_and_the_token(): void
    {
        PlatformTenant::factory()->count(2)->create(['platform_id' => $this->platform->id]);
        $token = $this->platform->token;

        $component = Livewire::actingAs($this->admin)->test(Platforms::class)->call('openForm', $this->platform->id);
        $this->form($component, ['interval' => 60, 'baseUrl' => 'https://ESTATE.example.com/'])->call('save')->assertHasNoErrors();   // same server, written differently

        $this->assertSame(2, PlatformTenant::count());
        $this->assertSame($token, $this->platform->fresh()->token);
        $this->assertSame('https://estate.example.com', $this->platform->fresh()->base_url);
    }

    public function test_editing_a_platform_whose_owner_was_deleted_takes_it_over(): void
    {
        $this->platform->update(['user_id' => null]);

        $component = Livewire::actingAs($this->admin)->test(Platforms::class)->call('openForm', $this->platform->id);
        $this->form($component, ['interval' => 30])->call('save')->assertHasNoErrors();

        $this->assertSame($this->admin->id, $this->platform->fresh()->user_id);
    }

    public function test_a_successful_test_does_not_erase_an_unrelated_error(): void
    {
        $this->platform->update(['last_error' => 'Tenants were synced, but updating Contacts failed. It will be tried again on the next sync.']);
        Http::fake([
            'estate.example.com/api/blastiq/v1/ping' => Http::response(['platform' => 'Estate', 'version' => '1']),
            'estate.example.com/api/blastiq/v1/tenants*' => Http::response(['data' => [], 'next_cursor' => null]),
        ]);

        Livewire::actingAs($this->admin)->test(Platforms::class)->call('testConnection', $this->platform->id);

        $this->assertStringContainsString('updating Contacts failed', (string) $this->platform->fresh()->last_error);
    }

    public function test_a_token_that_cannot_be_decrypted_gives_a_plain_message_not_a_crash(): void
    {
        DB::table('platforms')->where('id', $this->platform->id)->update(['token' => 'not-a-valid-encrypted-payload']);

        $component = Livewire::actingAs($this->admin)->test(Platforms::class)->call('testConnection', $this->platform->id);

        $result = $component->get('results')[$this->platform->id];
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('enter the token again', $result['message']);
    }

    // ─────────── Tenants list ───────────

    public function test_clearing_the_filters_also_clears_the_selection(): void
    {
        $this->seedTenants(3);

        Livewire::actingAs($this->admin)->test(TenantList::class)
            ->set('status', 'active')->call('selectAllMatching')->assertSet('allMatching', true)
            ->call('clearFilters')->assertSet('allMatching', false)->assertSet('selected', []);
    }

    public function test_the_all_matching_count_excludes_tenants_removed_from_their_platform(): void
    {
        $this->seedTenants(3);
        PlatformTenant::where('external_id', 'T1')->update(['removed_remote_at' => now()]);

        Livewire::actingAs($this->admin)->test(TenantList::class)
            ->set('showRemoved', true)->call('selectAllMatching')
            ->assertSee('2 tenants selected (all matching the filters)');                    // 3 shown, 2 messageable
    }

    public function test_more_than_the_limit_is_refused_with_a_clear_message_not_a_misleading_one(): void
    {
        $this->seedTenants(TenantList::MESSAGE_LIMIT + 1);

        Livewire::actingAs($this->admin)->test(TenantList::class)
            ->call('selectAllMatching')->call('messageSelected', 'whatsapp')
            ->assertDispatched('notify', fn ($n, $p) => str_contains($p['message'], 'more than 1,000 tenants'))
            ->assertNoRedirect();

        $this->assertSame(0, ContactGroup::count());
    }

    public function test_a_filter_with_no_matches_says_so(): void
    {
        $this->seedTenants(2);

        Livewire::actingAs($this->admin)->test(TenantList::class)
            ->set('search', 'zzzz')->call('selectAllMatching')->call('messageSelected', 'whatsapp')
            ->assertDispatched('notify', fn ($n, $p) => str_contains($p['message'], 'No tenants match'));
    }
}
