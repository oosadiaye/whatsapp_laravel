<?php

declare(strict_types=1);

namespace Tests\Feature\Tenants;

use App\Models\Platform;
use App\Models\PlatformTenant;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class TenantModelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_token_is_encrypted_at_rest_and_hidden_from_serialisation(): void
    {
        $platform = Platform::factory()->create(['token' => 'tok_super_secret_value']);

        $raw = (string) DB::table('platforms')->where('id', $platform->id)->value('token');
        $this->assertStringNotContainsString('tok_super_secret_value', $raw);
        $this->assertSame('tok_super_secret_value', $platform->fresh()->token);
        $this->assertArrayNotHasKey('token', $platform->toArray());
        $this->assertStringNotContainsString('tok_super_secret_value', $platform->toJson());
    }

    public function test_a_tenant_id_is_unique_within_a_platform_but_not_across_platforms(): void
    {
        $a = Platform::factory()->create();
        $b = Platform::factory()->create();
        PlatformTenant::factory()->create(['platform_id' => $a->id, 'external_id' => '7']);
        PlatformTenant::factory()->create(['platform_id' => $b->id, 'external_id' => '7']);   // fine

        $this->expectException(UniqueConstraintViolationException::class);
        PlatformTenant::factory()->create(['platform_id' => $a->id, 'external_id' => '7']);
    }

    public function test_due_follows_each_platforms_own_interval_and_last_attempt(): void
    {
        $never = Platform::factory()->create(['sync_interval_minutes' => 15, 'last_sync_started_at' => null]);
        $recent = Platform::factory()->create(['sync_interval_minutes' => 15, 'last_sync_started_at' => now()->subMinutes(5)]);
        $old = Platform::factory()->create(['sync_interval_minutes' => 15, 'last_sync_started_at' => now()->subMinutes(16)]);
        $slow = Platform::factory()->create(['sync_interval_minutes' => 60, 'last_sync_started_at' => now()->subMinutes(30)]);
        $off = Platform::factory()->create(['is_active' => false, 'last_sync_started_at' => null]);

        $dueIds = Platform::due()->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$never->id, $old->id], $dueIds);
        $this->assertNotContains($recent->id, $dueIds);
        $this->assertNotContains($slow->id, $dueIds);
        $this->assertNotContains($off->id, $dueIds);
    }

    public function test_deleting_a_platform_removes_its_mirror(): void
    {
        $platform = Platform::factory()->create();
        PlatformTenant::factory()->count(3)->create(['platform_id' => $platform->id]);

        $platform->delete();

        $this->assertSame(0, PlatformTenant::count());
    }

    public function test_a_tenant_gone_from_its_platform_counts_as_cancelled_for_groups(): void
    {
        $live = PlatformTenant::factory()->make(['status' => 'trial', 'removed_remote_at' => null]);
        $gone = PlatformTenant::factory()->make(['status' => 'active', 'removed_remote_at' => now()]);

        $this->assertSame('trial', $live->effectiveStatus());
        $this->assertSame('cancelled', $gone->effectiveStatus());
        $this->assertTrue($gone->isRemoved());
    }

    public function test_owner_contact_needs_a_phone_or_an_email(): void
    {
        $this->assertTrue(PlatformTenant::factory()->make(['owner_phone' => null, 'owner_email' => 'a@x.test'])->hasOwnerContact());
        $this->assertTrue(PlatformTenant::factory()->make(['owner_phone' => '+2348012345678', 'owner_email' => null])->hasOwnerContact());
        $this->assertFalse(PlatformTenant::factory()->make(['owner_phone' => null, 'owner_email' => null])->hasOwnerContact());
    }

    public function test_only_admin_and_manager_hold_the_tenant_permissions(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $role = function (string $name): User {
            $u = User::factory()->create(['is_active' => true]);
            $u->assignRole($name);

            return $u;
        };

        foreach (['super_admin', 'admin', 'manager'] as $name) {
            $user = $role($name);
            $this->assertTrue($user->can('tenants.view'), "$name should view");
            $this->assertTrue($user->can('tenants.manage'), "$name should manage");
        }
        foreach (['user', 'agent'] as $name) {
            $user = $role($name);
            $this->assertFalse($user->can('tenants.view'), "$name must not view");
            $this->assertFalse($user->can('tenants.manage'), "$name must not manage");
        }
    }
}
