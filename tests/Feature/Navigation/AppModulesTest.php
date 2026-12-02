<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use App\Models\User;
use App\Support\Navigation\AppModules;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AppModulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    /** @return list<string> */
    private function keys(User $user): array
    {
        return array_map(fn ($module) => $module->key, AppModules::visibleTo($user));
    }

    public function test_every_page_points_at_a_real_named_route(): void
    {
        foreach (AppModules::all() as $module) {
            foreach ($module->pages as $page) {
                $this->assertTrue(Route::has($page->route), "{$module->key}: route [{$page->route}] does not exist");
            }
        }
    }

    public function test_module_keys_are_unique_and_every_hue_has_a_tile_colour(): void
    {
        $modules = AppModules::all();
        $this->assertSame(count($modules), count(array_unique(array_map(fn ($m) => $m->key, $modules))));

        $css = file_get_contents(resource_path('css/app.css'));
        foreach ($modules as $module) {
            $this->assertStringContainsString('.app-tile--'.$module->hue.' ', $css, "no tile colour for hue [{$module->hue}]");
        }
    }

    public function test_an_admin_sees_every_module_that_is_switched_on(): void
    {
        $this->assertSame(
            ['dashboard', 'inbox', 'whatsapp', 'email', 'audience', 'leads', 'meetings', 'tenants', 'tasks', 'reports', 'settings', 'team'],
            $this->keys($this->userWithRole('admin')),
        );
    }

    public function test_an_agent_only_sees_the_modules_their_permissions_open(): void
    {
        $keys = $this->keys($this->userWithRole('agent'));

        $this->assertContains('dashboard', $keys);
        foreach (['tenants', 'settings', 'team'] as $hidden) {
            $this->assertNotContains($hidden, $keys, "an agent must not get the [{$hidden}] tile");
        }
    }

    public function test_a_manager_gets_tenants_and_team_but_not_user_management(): void
    {
        $manager = $this->userWithRole('manager');

        $this->assertContains('tenants', $this->keys($manager));

        $team = collect(AppModules::visibleTo($manager))->firstWhere('key', 'team');
        $labels = array_map(fn ($page) => $page->label, $team?->visiblePages($manager) ?? []);
        $this->assertContains('Team', $labels);
        $this->assertNotContains('Users', $labels);      // users.view is admin-only, exactly as the old sidebar had it
    }

    public function test_the_statuses_link_needs_tasks_view_as_well_as_status_manage(): void
    {
        // The old sidebar nested it under tasks.view: managing statuses alone must not open a Tasks tile.
        $onlyStatuses = User::factory()->create(['is_active' => true]);
        $onlyStatuses->givePermissionTo('tasks.status.manage');
        $this->assertNotContains('tasks', $this->keys($onlyStatuses));

        $both = User::factory()->create(['is_active' => true]);
        $both->givePermissionTo(['tasks.status.manage', 'tasks.view']);
        $tasks = collect(AppModules::visibleTo($both))->firstWhere('key', 'tasks');
        $this->assertContains('Statuses', array_map(fn ($page) => $page->label, $tasks->visiblePages($both)));
    }

    public function test_a_user_with_no_permissions_still_gets_the_dashboard_tile_only(): void
    {
        $nobody = User::factory()->create(['is_active' => true]);

        $this->assertSame(['dashboard'], $this->keys($nobody));
    }

    public function test_the_mailbox_page_needs_its_feature_switch(): void
    {
        $admin = $this->userWithRole('admin');
        $labels = function () use ($admin): array {
            $email = collect(AppModules::visibleTo($admin))->firstWhere('key', 'email');

            return array_map(fn ($page) => $page->label, $email->visiblePages($admin));
        };

        config(['mail_client.enabled' => false]);
        $this->assertNotContains('Mailbox', $labels());

        config(['mail_client.enabled' => true]);
        $this->assertContains('Mailbox', $labels());
    }

    public function test_a_tile_opens_the_first_page_the_person_may_see(): void
    {
        $admin = $this->userWithRole('admin');

        $inbox = collect(AppModules::visibleTo($admin))->firstWhere('key', 'inbox');
        $this->assertSame('conversations.index', $inbox->landingRoute($admin));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function routeOwners(): array
    {
        return [
            'dashboard' => ['dashboard', 'dashboard'],
            'inbox' => ['conversations.index', 'inbox'],
            'call workspace' => ['calls.workspace', 'inbox'],
            'voicemail' => ['voicemails.index', 'inbox'],
            'wa campaigns' => ['campaigns.create', 'whatsapp'],
            'wa templates' => ['templates.index', 'whatsapp'],
            'email campaigns' => ['email-campaigns.create', 'email'],
            'mailbox' => ['mailbox.inbox', 'email'],
            'contacts' => ['contacts.index', 'audience'],
            'groups' => ['groups.index', 'audience'],
            'leads' => ['leads.index', 'leads'],
            'approvals' => ['lead-approvals.index', 'leads'],
            'meetings' => ['meetings.index', 'meetings'],
            'tenants' => ['tenants.index', 'tenants'],
            'platforms' => ['tenants.platforms', 'tenants'],
            'my tasks' => ['tasks.mine', 'tasks'],
            'board' => ['tasks.index', 'tasks'],
            'all boards' => ['boards.index', 'tasks'],
            'statuses' => ['task-statuses.index', 'tasks'],
            'reports' => ['reports.index', 'reports'],
            'settings' => ['settings.index', 'settings'],
            'team' => ['team.index', 'team'],
            'wallboard' => ['wallboard', 'team'],
            'users' => ['users.index', 'team'],
            'email suppressions' => ['email-suppressions.index', 'email'],
            'google callback' => ['google.callback', 'meetings'],
        ];
    }

    #[DataProvider('routeOwners')]
    public function test_each_route_belongs_to_the_module_it_is_filed_under(string $routeName, string $expectedKey): void
    {
        config(['mail_client.enabled' => true]);
        $module = AppModules::current($this->userWithRole('admin'), $routeName);

        $this->assertSame($expectedKey, $module?->key, "[{$routeName}] should open the [{$expectedKey}] module");
    }

    public function test_pages_outside_every_module_have_no_current_module(): void
    {
        $admin = $this->userWithRole('admin');

        $this->assertNull(AppModules::current($admin, 'profile.edit'));
        $this->assertNull(AppModules::current($admin, 'home'));
        $this->assertNull(AppModules::current($admin, null));
    }

    public function test_a_module_the_person_cannot_use_is_never_current_even_on_its_route(): void
    {
        // An agent hitting a tenants route (which the route itself would 403) must not get the tenants sidebar.
        $this->assertNull(AppModules::current($this->userWithRole('agent'), 'tenants.index'));
    }
}
