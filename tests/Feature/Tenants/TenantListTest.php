<?php

declare(strict_types=1);

namespace Tests\Feature\Tenants;

use App\Livewire\Tenants\TenantList;
use App\Models\Platform;
use App\Models\PlatformTenant;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

final class TenantListTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
    }

    private function tenant(Platform $platform, string $name, array $over = []): PlatformTenant
    {
        return PlatformTenant::factory()->create(array_merge(['platform_id' => $platform->id, 'name' => $name], $over));
    }

    private function page(array $params = [])
    {
        return Livewire::actingAs($this->admin)->withQueryParams($params)->test(TenantList::class);
    }

    public function test_the_page_renders_for_managers_and_is_forbidden_to_others(): void
    {
        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole('manager');
        $this->actingAs($manager)->get(route('tenants.index'))->assertOk()->assertSee('Tenants');

        foreach (['user', 'agent'] as $role) {
            $user = User::factory()->create(['is_active' => true]);
            $user->assignRole($role);
            $this->actingAs($user)->get(route('tenants.index'))->assertForbidden();
        }
    }

    public function test_the_dropdown_lists_live_tenants_and_picking_several_selects_them(): void
    {
        $estate = Platform::factory()->create(['name' => 'Estate']);
        $a = $this->tenant($estate, 'Palm Estate');
        $b = $this->tenant($estate, 'Cedar Estate');
        $this->tenant($estate, 'Gone Estate', ['removed_remote_at' => now()]);

        $this->page()
            ->assertSee('Select tenants…')
            ->assertSeeInOrder(['Cedar Estate', 'Palm Estate'])
            ->assertViewHas('pickable', fn ($rows) => $rows->pluck('name')->all() === ['Cedar Estate', 'Palm Estate']);

        $this->page()
            ->call('selectAllMatching')
            ->assertSet('allMatching', true)
            ->set('selected', [$a->id, $b->id])
            ->assertSet('allMatching', false)
            ->assertSee('2 tenants selected');
    }

    public function test_it_lists_tenants_with_per_platform_counts(): void
    {
        $estate = Platform::factory()->create(['name' => 'Estate']);
        $school = Platform::factory()->create(['name' => 'School']);
        $this->tenant($estate, 'Palm Estate');
        $this->tenant($estate, 'Cedar Estate');
        $this->tenant($school, 'Hope Academy');
        $this->tenant($school, 'Gone School', ['removed_remote_at' => now()]);

        $this->page()
            ->assertSee('Palm Estate')->assertSee('Hope Academy')
            ->assertDontSee('Gone School')                        // removed ones hidden by default
            ->assertSee('All platforms')
            ->set('platform', (string) $school->id)
            ->assertSee('Hope Academy')->assertDontSee('Palm Estate');
    }

    public function test_each_filter_narrows_the_list(): void
    {
        $p = Platform::factory()->create();
        $this->tenant($p, 'Trial One', ['status' => 'trial', 'plan' => 'Starter', 'trial_ends_at' => now()->addDays(3), 'last_active_at' => now()]);
        $this->tenant($p, 'Trial Far', ['status' => 'trial', 'plan' => 'Starter', 'trial_ends_at' => now()->addDays(40), 'last_active_at' => now()]);
        $this->tenant($p, 'Paying Co', ['status' => 'active', 'plan' => 'Pro', 'last_active_at' => now()->subDays(45)]);
        $this->tenant($p, 'Silent Co', ['status' => 'active', 'plan' => 'Pro', 'last_active_at' => null]);

        $this->page()->set('status', 'trial')->assertSee('Trial One')->assertSee('Trial Far')->assertDontSee('Paying Co');
        $this->page()->set('plan', 'Pro')->assertSee('Paying Co')->assertDontSee('Trial One');
        $this->page()->set('trialDays', '7')->assertSee('Trial One')->assertDontSee('Trial Far')->assertDontSee('Paying Co');
        $this->page()->set('inactiveDays', '30')->assertSee('Paying Co')->assertDontSee('Trial One')
            ->assertDontSee('Silent Co');                       // no activity data is not "inactive"
    }

    public function test_search_matches_name_domain_and_owner_and_treats_wildcards_literally(): void
    {
        $p = Platform::factory()->create();
        $this->tenant($p, 'Palm Estate', ['domain' => 'palm.example.com', 'owner_name' => 'Ada Obi', 'owner_email' => 'ada@palm.test']);
        $this->tenant($p, '100% Gold', ['owner_name' => 'Bola']);
        $this->tenant($p, 'Other', ['owner_name' => 'Chika']);

        $this->page()->set('search', 'palm.example')->assertSee('Palm Estate')->assertDontSee('Other');
        $this->page()->set('search', 'Ada')->assertSee('Palm Estate')->assertDontSee('Other');
        $this->page()->set('search', 'ada@palm')->assertSee('Palm Estate');
        $this->page()->set('search', '%')->assertSee('100% Gold')->assertDontSee('Palm Estate')->assertDontSee('Other');
        $this->page()->set('search', '_')->assertDontSee('Palm Estate');
    }

    public function test_removed_tenants_can_be_shown_and_are_marked(): void
    {
        $p = Platform::factory()->create();
        $this->tenant($p, 'Vanished Ltd', ['removed_remote_at' => now()]);

        $this->page()->assertDontSee('Vanished Ltd')->set('showRemoved', true)->assertSee('Vanished Ltd')->assertSee('Removed');
    }

    public function test_hand_edited_url_values_are_ignored_not_trusted(): void
    {
        $p = Platform::factory()->create();
        $this->tenant($p, 'Visible Co', ['status' => 'active']);

        $this->page(['status' => 'nonsense', 'platform' => 'abc; drop table', 'trial' => '-5', 'inactive' => 'x', 'sort' => 'password; --', 'dir' => 'sideways'])
            ->assertOk()->assertSee('Visible Co');
        $this->page(['platform' => '99999'])->assertDontSee('Visible Co');   // a real number that matches nothing still filters
    }

    public function test_sorting_toggles_direction_and_rejects_unknown_columns(): void
    {
        $p = Platform::factory()->create();
        $this->tenant($p, 'Alpha');
        $this->tenant($p, 'Zulu');

        $page = $this->page();
        $page->assertSeeInOrder(['Alpha', 'Zulu'])->call('sortBy', 'name')->assertSet('dir', 'desc')->assertSeeInOrder(['Zulu', 'Alpha']);
        $page->call('sortBy', 'password')->assertSet('sort', 'name');
    }

    public function test_it_paginates(): void
    {
        $p = Platform::factory()->create();
        for ($i = 1; $i <= 30; $i++) {
            $this->tenant($p, sprintf('Tenant %02d', $i));
        }

        // The table shows 25 per page; the dropdown still offers all 30 to pick from.
        $this->page()->assertSee('30 tenants')
            ->assertViewHas('tenants', fn ($rows) => $rows->count() === 25 && $rows->total() === 30)
            ->assertViewHas('pickable', fn ($rows) => $rows->count() === 30);
    }

    public function test_the_side_panel_shows_the_profile_and_escapes_everything(): void
    {
        $p = Platform::factory()->create(['name' => 'Estate']);
        $t = $this->tenant($p, '<script>alert(1)</script> Co', [
            'owner_name' => 'Ada', 'owner_email' => 'ada@example.com', 'owner_phone' => '+2348012345678', 'plan' => 'Pro', 'users_count' => 12,
            'url' => 'https://estate.example.com/t/1', 'extra' => ['units' => 120, 'flag' => true, 'note' => '<img src=x onerror=alert(1)>'],
        ]);

        $page = $this->page()->call('openTenant', $t->id);

        $page->assertSee('ada@example.com')->assertSee('+2348012345678')->assertSee('Pro')
            ->assertSee('Units')->assertSee('120')->assertSee('Yes')
            ->assertSee('Open in Estate')
            ->assertDontSee('<script>alert(1)</script>', escape: false)
            ->assertDontSee('<img src=x onerror=alert(1)>', escape: false);
        $this->assertStringContainsString('href="https://estate.example.com/t/1"', $page->html());
    }

    public function test_a_non_https_platform_link_is_never_rendered(): void
    {
        $p = Platform::factory()->create();
        $t = $this->tenant($p, 'Linky', ['url' => 'javascript:alert(1)']);

        $this->page()->call('openTenant', $t->id)->assertDontSee('javascript:alert', escape: false)->assertDontSee('Open in');
    }

    public function test_the_panel_cannot_be_forced_open_by_a_user_without_permission(): void
    {
        $agent = User::factory()->create(['is_active' => true]);
        $agent->assignRole('agent');
        $t = $this->tenant(Platform::factory()->create(), 'Secret Co');

        Livewire::actingAs($agent)->test(TenantList::class)->assertForbidden();
    }

    public function test_empty_states_guide_the_next_step(): void
    {
        $this->page()->assertSee('No platforms connected yet')->assertSee('Connect a platform');

        $p = Platform::factory()->create();
        $this->page()->assertSee('No tenants yet');

        $this->tenant($p, 'Only One');
        $this->page()->set('search', 'zzz')->assertSee('No tenants match these filters')->call('clearFilters')->assertSee('Only One');
    }
}
