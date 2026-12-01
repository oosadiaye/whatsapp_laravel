<?php

declare(strict_types=1);

namespace Tests\Feature\Tenants;

use App\Models\Platform;
use App\Models\PlatformTenant;
use App\Services\Tenants\PlatformFeedException;
use App\Services\Tenants\TenantSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TenantSyncTest extends TestCase
{
    use RefreshDatabase;

    private Platform $platform;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platform = Platform::factory()->create(['base_url' => 'https://estate.example.com', 'name' => 'Estate']);
    }

    private function tenant(int $id, array $over = []): array
    {
        return array_merge(['id' => $id, 'name' => "Tenant $id", 'status' => 'active', 'plan' => 'Basic',
            'owner' => ['name' => "Owner $id", 'email' => "owner$id@example.com", 'phone' => '+2348012345'.str_pad((string) $id, 3, '0', STR_PAD_LEFT)]], $over);
    }

    /** A second Http::fake() in one test does not replace the first, so start from a fresh client each time. */
    private function freshHttp(): void
    {
        Http::swap(new HttpFactory);
    }

    private function feed(array ...$pages): void
    {
        $this->freshHttp();
        $sequence = Http::sequence();
        foreach ($pages as $i => $tenants) {
            $sequence->push(['data' => $tenants, 'next_cursor' => $i < count($pages) - 1 ? 'c'.($i + 1) : null]);
        }
        Http::fake(['estate.example.com/*' => $sequence]);
    }

    private function sync(bool $full = false): array
    {
        return app(TenantSyncService::class)->sync($this->platform->fresh(), $full);
    }

    public function test_a_first_pass_creates_the_mirror_across_pages(): void
    {
        $this->feed([$this->tenant(1), $this->tenant(2)], [$this->tenant(3)]);

        $result = $this->sync();

        $this->assertSame(3, $result['created']);
        $this->assertSame(3, PlatformTenant::where('platform_id', $this->platform->id)->count());
        $row = PlatformTenant::firstWhere('external_id', '2');
        $this->assertSame('Tenant 2', $row->name);
        $this->assertSame('owner2@example.com', $row->owner_email);
        $platform = $this->platform->fresh();
        $this->assertSame(3, $platform->tenant_count);
        $this->assertNotNull($platform->last_synced_at);
        $this->assertNotNull($platform->sync_cursor);
        $this->assertNull($platform->last_error);
    }

    public function test_the_same_feed_twice_changes_nothing_and_a_change_is_an_update(): void
    {
        $this->feed([$this->tenant(1), $this->tenant(2)]);
        $this->sync();

        $this->feed([$this->tenant(1), $this->tenant(2)]);
        $again = $this->sync();
        $this->assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 2, 'skipped' => 0, 'removed' => 0, 'contacts' => null], $again);

        $this->feed([$this->tenant(1, ['status' => 'suspended', 'plan' => 'Pro']), $this->tenant(2)]);
        $changed = $this->sync();
        $this->assertSame(1, $changed['updated']);
        $this->assertSame('suspended', PlatformTenant::firstWhere('external_id', '1')->status);
        $this->assertSame(2, PlatformTenant::count());
    }

    public function test_malformed_items_are_skipped_and_counted_not_fatal(): void
    {
        $this->feed([$this->tenant(1), ['id' => 2], 'garbage', $this->tenant(3)]);

        $result = $this->sync();

        $this->assertSame(2, $result['created']);
        $this->assertSame(2, $result['skipped']);
    }

    public function test_the_watermark_is_sent_on_normal_passes_and_not_on_full_ones(): void
    {
        $this->feed([$this->tenant(1)]);
        $this->sync();
        $cursor = $this->platform->fresh()->sync_cursor;
        $this->assertNotNull($cursor);

        $this->feed([]);
        $this->sync();
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'updated_since='));

        $this->feed([$this->tenant(1)]);       // a full pass sees everything (an empty one would be refused, see the safeguard tests)
        $this->sync(full: true);
        Http::assertSent(fn (Request $r) => ! str_contains($r->url(), 'updated_since='));
    }

    public function test_a_failed_pass_keeps_the_mirror_and_the_watermark_and_records_a_plain_reason(): void
    {
        $this->feed([$this->tenant(1)]);
        $this->sync();
        $before = $this->platform->fresh();

        $this->freshHttp();
        Http::fake(['estate.example.com/*' => Http::response(['error' => 'x'], 401)]);

        try {
            $this->sync();
            $this->fail('expected failure');
        } catch (PlatformFeedException $e) {
            $this->assertStringContainsString('rejected the token', $e->getMessage());
        }

        $after = $this->platform->fresh();
        $this->assertSame(1, PlatformTenant::count());
        $this->assertSame($before->sync_cursor, $after->sync_cursor);
        $this->assertStringContainsString('rejected the token', (string) $after->last_error);
        $this->assertNotNull($after->last_synced_at);   // the last GOOD sync time is kept
    }

    public function test_a_failure_halfway_through_leaves_earlier_good_data_and_does_not_move_the_watermark(): void
    {
        Http::fake(['estate.example.com/*' => Http::sequence()
            ->push(['data' => [$this->tenant(1)], 'next_cursor' => 'c1'])
            ->push([], 500)]);

        try {
            $this->sync();
        } catch (PlatformFeedException) {
        }

        $this->assertNull($this->platform->fresh()->sync_cursor);          // retried from the start next time
        $this->assertNotNull($this->platform->fresh()->last_error);
    }

    public function test_a_full_pass_marks_missing_tenants_removed_and_restores_returned_ones(): void
    {
        $this->feed([$this->tenant(1), $this->tenant(2), $this->tenant(3)]);
        $this->sync();

        $this->feed([$this->tenant(1), $this->tenant(3)]);
        $result = $this->sync(full: true);

        $this->assertSame(1, $result['removed']);
        $this->assertTrue(PlatformTenant::firstWhere('external_id', '2')->isRemoved());
        $this->assertFalse(PlatformTenant::firstWhere('external_id', '1')->isRemoved());
        $this->assertSame(2, $this->platform->fresh()->tenant_count);
        $this->assertNotNull($this->platform->fresh()->last_full_sync_at);

        $this->feed([$this->tenant(1), $this->tenant(2), $this->tenant(3)]);
        $back = $this->sync(full: true);

        $this->assertFalse(PlatformTenant::firstWhere('external_id', '2')->isRemoved());   // came back
        $this->assertSame(1, $back['updated']);
        $this->assertSame(0, $back['removed']);
    }

    public function test_a_normal_pass_never_marks_anything_removed(): void
    {
        $this->feed([$this->tenant(1), $this->tenant(2)]);
        $this->sync();

        $this->feed([$this->tenant(1)]);     // an incremental feed only lists changes
        $this->sync();

        $this->assertFalse(PlatformTenant::firstWhere('external_id', '2')->isRemoved());
    }

    public function test_tenants_of_other_platforms_are_never_touched(): void
    {
        $other = Platform::factory()->create();
        $theirs = PlatformTenant::factory()->create(['platform_id' => $other->id, 'external_id' => '1', 'name' => 'Theirs']);
        $this->feed([$this->tenant(1)]);

        $this->sync(full: true);

        $this->assertSame('Theirs', $theirs->fresh()->name);
        $this->assertFalse($theirs->fresh()->isRemoved());
    }

    public function test_a_parallel_pass_is_refused_while_one_is_running(): void
    {
        Http::fake();
        $lock = Cache::lock('platform-sync:'.$this->platform->id, 60);
        $this->assertTrue($lock->get());

        try {
            $this->expectException(PlatformFeedException::class);
            $this->expectExceptionMessage('already running');
            $this->sync();
        } finally {
            $lock->release();
        }
    }

    public function test_the_command_runs_only_due_platforms_and_isolates_failures(): void
    {
        $failing = Platform::factory()->create(['base_url' => 'https://broken.example.com', 'name' => 'Broken']);
        $notDue = Platform::factory()->create(['base_url' => 'https://later.example.com', 'last_sync_started_at' => now()->subMinutes(2)]);
        Http::fake([
            'broken.example.com/*' => Http::response([], 500),
            'estate.example.com/*' => Http::response(['data' => [$this->tenant(1)], 'next_cursor' => null]),
            'later.example.com/*' => Http::response(['data' => [], 'next_cursor' => null]),
        ]);

        $this->artisan('platforms:sync', ['--now' => true])->assertFailed();   // one platform failed, so the exit code says so

        $this->assertSame(1, PlatformTenant::where('platform_id', $this->platform->id)->count());   // the good one synced
        $this->assertNotNull($failing->fresh()->last_error);                                          // the bad one recorded
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'later.example.com'));          // not due, not called
        $this->assertNull($notDue->fresh()->last_synced_at);
    }

    public function test_a_failing_platform_is_retried_at_its_own_pace_not_every_minute(): void
    {
        Http::fake(['estate.example.com/*' => Http::response([], 500)]);

        $this->artisan('platforms:sync', ['--now' => true])->assertFailed();       // first attempt fails
        $this->artisan('platforms:sync', ['--now' => true])->assertSuccessful();   // not due again yet: nothing is attempted

        Http::assertSentCount(1);
    }

    public function test_full_option_and_single_platform_option(): void
    {
        $other = Platform::factory()->create(['base_url' => 'https://other.example.com', 'last_sync_started_at' => now()]);
        Http::fake([
            'estate.example.com/*' => Http::response(['data' => [$this->tenant(1)], 'next_cursor' => null]),
            'other.example.com/*' => Http::response(['data' => [$this->tenant(9)], 'next_cursor' => null]),
        ]);

        $this->artisan('platforms:sync', ['--full' => true, '--now' => true])->assertSuccessful();   // both, though $other is not due
        $this->assertSame(1, PlatformTenant::where('platform_id', $other->id)->count());

        $this->artisan('platforms:sync', ['--platform' => $other->id, '--now' => true])->assertSuccessful();
    }

    public function test_inactive_platforms_are_not_synced(): void
    {
        $this->platform->update(['is_active' => false]);
        Http::fake();

        $this->artisan('platforms:sync', ['--now' => true])->assertSuccessful();
        $this->artisan('platforms:sync', ['--full' => true, '--now' => true])->assertSuccessful();

        Http::assertNothingSent();
    }
}
