<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class HomeScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function userWithRole(string $role, array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(['is_active' => true], $attributes));
        $user->assignRole($role);

        return $user;
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get(route('home'))->assertRedirect(route('login'));
    }

    public function test_the_app_name_from_admin_settings_titles_the_home_screen_and_sidebar(): void
    {
        $admin = $this->userWithRole('admin');

        // Saved through the real Settings form, which used to drop this field.
        $this->actingAs($admin)->put(route('settings.update'), ['app_name' => 'Acme Hub'])->assertSessionHasNoErrors();

        $this->actingAs($admin)->get(route('home'))->assertOk()->assertSee('Acme Hub')->assertDontSee('>Apps<', false);
        $this->actingAs($admin)->get(route('tasks.mine'))->assertOk()->assertSee('Acme Hub');
    }

    public function test_the_root_address_lands_on_the_home_screen(): void
    {
        $this->get('/')->assertRedirect(route('home'));
    }

    public function test_signing_in_lands_on_the_home_screen(): void
    {
        $user = $this->userWithRole('admin', ['password' => bcrypt('a-long-password-1')]);

        $this->post(route('login'), ['email' => $user->email, 'password' => 'a-long-password-1'])
            ->assertRedirect(route('home', absolute: false));
    }

    public function test_an_admin_sees_a_tile_for_each_module_linking_to_its_first_page(): void
    {
        $response = $this->actingAs($this->userWithRole('admin', ['name' => 'Ada Obi']))->get(route('home'));

        $response->assertOk()
            ->assertSee('Ada')
            ->assertSee('Inbox &amp; Calls', false)
            ->assertSee('Tenants')
            ->assertSee('Team &amp; access', false)
            ->assertSee('href="'.route('conversations.index').'"', false)
            ->assertSee('href="'.route('tenants.index').'"', false);
    }

    public function test_an_agent_never_gets_a_tile_or_link_for_what_they_may_not_open(): void
    {
        $response = $this->actingAs($this->userWithRole('agent'))->get(route('home'));

        $response->assertOk()
            ->assertDontSee('Tenants')
            ->assertDontSee('href="'.route('tenants.index').'"', false)
            ->assertDontSee('href="'.route('users.index').'"', false)
            ->assertDontSee('href="'.route('settings.index').'"', false);
    }

    public function test_the_home_screen_has_no_sidebar_but_keeps_profile_and_sign_out(): void
    {
        $response = $this->actingAs($this->userWithRole('admin'))->get(route('home'));

        $response->assertOk()
            ->assertDontSee('lg:pl-64')                       // no sidebar offset
            ->assertDontSee('aria-label="Open sidebar"', false)
            ->assertSee(route('profile.edit'), false)
            ->assertSee(route('logout'), false);
    }

    public function test_inside_a_module_the_sidebar_shows_only_that_modules_pages(): void
    {
        $response = $this->actingAs($this->userWithRole('admin'))->get(route('tenants.index'));

        $response->assertOk()
            ->assertSee('aria-label="Tenants"', false)
            ->assertSee('href="'.route('tenants.platforms').'"', false)
            ->assertSee('aria-label="All modules"', false)    // the way back to the tiles
            ->assertDontSee('href="'.route('campaigns.index').'"', false)
            ->assertDontSee('href="'.route('contacts.index').'"', false)
            ->assertDontSee('href="'.route('users.index').'"', false);
    }

    public function test_the_launch_icon_is_multicoloured_in_the_top_bar_and_the_sidebar(): void
    {
        $html = $this->actingAs($this->userWithRole('admin'))->get(route('tenants.index'))->getContent();

        // Two launch icons (top bar + sidebar), nine dots each, drawn from the tile colours.
        $this->assertSame(18, substr_count($html, 'fill: rgb(var(--app-'));
        foreach (['green', 'blue', 'violet', 'orange', 'rose', 'amber', 'cyan', 'pink', 'teal'] as $hue) {
            $this->assertStringContainsString('rgb(var(--app-'.$hue.'))', $html);
        }
    }

    public function test_the_current_page_is_highlighted_in_its_modules_sidebar(): void
    {
        $this->actingAs($this->userWithRole('admin'))->get(route('tenants.platforms'))
            ->assertOk()
            ->assertSeeInOrder(['href="'.route('tenants.platforms').'"', 'aria-current="page"'], false);
    }

    public function test_pages_outside_any_module_list_the_modules_instead_of_an_empty_sidebar(): void
    {
        $this->actingAs($this->userWithRole('admin'))->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('aria-label="Modules"', false)
            ->assertSee('href="'.route('tenants.index').'"', false)
            ->assertSee('href="'.route('contacts.index').'"', false);
    }

    public function test_a_module_with_live_counts_shows_them_on_its_tile(): void
    {
        $user = $this->userWithRole('admin');
        $response = $this->actingAs($user)->get(route('home'));

        // Inbox & Calls carries the two live badges the realtime pulse keeps fresh.
        $response->assertSee("bqBadgeWatcher('unread')", false)->assertSee("bqBadgeWatcher('missed-calls')", false);
    }
}
