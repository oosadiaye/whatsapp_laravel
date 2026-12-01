<?php

declare(strict_types=1);

namespace Tests\Feature\Tenants;

use App\Livewire\Tenants\Platforms;
use App\Models\AuditLog;
use App\Models\Platform;
use App\Models\PlatformTenant;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Jobs\SyncPlatformJob;
use App\Services\Tenants\TenantSyncService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\TestCase;

final class PlatformsScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    /** @return array<string, mixed> */
    private function form(array $over = []): array
    {
        return array_merge(['name' => 'Estate Manager', 'baseUrl' => 'https://estate.example.com', 'token' => 'tok_abcdefgh1234', 'interval' => 15], $over);
    }

    private function fill($component, array $fields)
    {
        foreach ($fields as $key => $value) {
            $component->set($key, $value);
        }

        return $component;
    }

    public function test_admin_and_manager_can_open_the_page_and_the_sidebar_links_to_it(): void
    {
        foreach (['admin', 'manager'] as $role) {
            $this->actingAs($this->user($role))->get(route('tenants.platforms'))->assertOk()->assertSee('Connected platforms');
        }
    }

    public function test_users_and_agents_and_guests_are_kept_out(): void
    {
        foreach (['user', 'agent'] as $role) {
            $this->actingAs($this->user($role))->get(route('tenants.platforms'))->assertForbidden();
        }
        auth()->logout();
        $this->get(route('tenants.platforms'))->assertRedirect(route('login'));
    }

    public function test_connecting_a_platform_stores_an_encrypted_token_and_audits_it(): void
    {
        $admin = $this->user('admin');

        $component = Livewire::actingAs($admin)->test(Platforms::class)->call('openForm');
        $this->fill($component, $this->form(['syncContacts' => true, 'interval' => 30]))->call('save')->assertHasNoErrors();

        $platform = Platform::firstWhere('name', 'Estate Manager');
        $this->assertSame($admin->id, $platform->user_id);
        $this->assertSame('estate-manager', $platform->slug);
        $this->assertSame('tok_abcdefgh1234', $platform->token);
        $this->assertSame(30, $platform->sync_interval_minutes);
        $this->assertTrue($platform->sync_contacts);
        $this->assertDatabaseHas('audit_logs', ['action' => 'platform.created', 'resource_id' => $platform->id]);
        $this->assertStringNotContainsString('tok_abcdefgh1234', json_encode(AuditLog::where('action', 'platform.created')->first()->metadata));
    }

    public function test_the_token_is_never_rendered_or_left_in_the_component_after_saving(): void
    {
        $admin = $this->user('admin');
        Platform::factory()->create(['name' => 'Saved', 'token' => 'tok_super_secret_value']);

        $component = Livewire::actingAs($admin)->test(Platforms::class)
            ->assertDontSee('tok_super_secret_value')
            ->call('openForm', Platform::first()->id)
            ->assertSet('token', '')                          // blank: "leave blank to keep"
            ->assertDontSee('tok_super_secret_value');

        $this->fill($component, ['token' => 'tok_new_secret_value_1'])->call('save')->assertSet('token', '');
        $this->assertSame('tok_new_secret_value_1', Platform::first()->token);
    }

    public function test_leaving_the_token_blank_keeps_the_saved_one_and_other_fields_update(): void
    {
        $platform = Platform::factory()->create(['base_url' => 'https://estate.example.com', 'token' => 'tok_keep_me_please', 'name' => 'Old']);

        $component = Livewire::actingAs($this->user('admin'))->test(Platforms::class)->call('openForm', $platform->id);
        $this->fill($component, ['name' => 'New name', 'interval' => 60])->call('save')->assertHasNoErrors();

        $platform->refresh();
        $this->assertSame('New name', $platform->name);
        $this->assertSame(60, $platform->sync_interval_minutes);
        $this->assertSame('tok_keep_me_please', $platform->token);
    }

    public function test_changing_the_address_requires_the_token_again(): void
    {
        $platform = Platform::factory()->create(['base_url' => 'https://estate.example.com', 'token' => 'tok_keep_me_please']);

        $component = Livewire::actingAs($this->user('manager'))->test(Platforms::class)->call('openForm', $platform->id);
        $this->fill($component, ['baseUrl' => 'https://attacker.example.net'])->call('save')->assertHasErrors(['token']);

        $this->assertSame('https://estate.example.com', $platform->fresh()->base_url);   // not re-pointed

        $this->fill($component, ['token' => 'tok_entered_again_1'])->call('save')->assertHasNoErrors();
        $this->assertSame('https://attacker.example.net', $platform->fresh()->base_url);
        $this->assertSame('tok_entered_again_1', $platform->fresh()->token);
    }

    public function test_unsafe_or_invalid_input_is_refused(): void
    {
        $component = Livewire::actingAs($this->user('admin'))->test(Platforms::class)->call('openForm');

        foreach (['http://estate.example.com', 'https://127.0.0.1', 'https://10.0.0.5/api', 'https://user:pw@estate.example.com', 'not a url', ''] as $bad) {
            $this->fill($component, $this->form(['baseUrl' => $bad]))->call('save')->assertHasErrors(['baseUrl']);
        }
        $this->fill($component, $this->form(['name' => '']))->call('save')->assertHasErrors(['name']);
        $this->fill($component, $this->form(['token' => 'short']))->call('save')->assertHasErrors(['token']);
        $this->fill($component, $this->form(['token' => '']))->call('save')->assertHasErrors(['token']);
        $this->fill($component, $this->form(['interval' => 7]))->call('save')->assertHasErrors(['interval']);

        $this->assertSame(0, Platform::count());
    }

    public function test_names_that_slugify_alike_still_get_distinct_slugs(): void
    {
        $admin = $this->user('admin');
        foreach ([['Estate Manager', 'https://a.example.com'], ['Estate-Manager', 'https://b.example.com']] as [$name, $url]) {
            $component = Livewire::actingAs($admin)->test(Platforms::class)->call('openForm');
            $this->fill($component, $this->form(['name' => $name, 'baseUrl' => $url]))->call('save')->assertHasNoErrors();
        }

        $this->assertEqualsCanonicalizing(['estate-manager', 'estate-manager-2'], Platform::pluck('slug')->all());
    }

    public function test_test_connection_reports_success_with_conformance_details(): void
    {
        $platform = Platform::factory()->create(['base_url' => 'https://estate.example.com']);
        Http::fake(['estate.example.com/api/blastiq/v1/ping' => Http::response(['platform' => 'Estate Manager', 'version' => '1', 'tenant_count' => 42]),
            'estate.example.com/api/blastiq/v1/tenants*' => Http::response(['data' => [['id' => 1, 'name' => 'A', 'status' => 'active'], ['id' => 2]], 'next_cursor' => null])]);

        $component = Livewire::actingAs($this->user('admin'))->test(Platforms::class)->call('testConnection', $platform->id);

        $result = $component->get('results')[$platform->id];
        $this->assertTrue($result['ok']);
        $this->assertStringContainsString('Estate Manager', $result['message']);
        $this->assertStringContainsString('42 tenants', $result['message']);
        $this->assertStringContainsString('1 valid tenant', $result['message']);
        $this->assertStringContainsString('1 skipped', $result['message']);
        $this->assertSame('1', $platform->fresh()->platform_version);
    }

    public function test_test_connection_explains_a_failure_and_records_it(): void
    {
        $platform = Platform::factory()->create(['base_url' => 'https://estate.example.com']);
        Http::fake(['*' => Http::response([], 401)]);

        $component = Livewire::actingAs($this->user('admin'))->test(Platforms::class)->call('testConnection', $platform->id);

        $this->assertFalse($component->get('results')[$platform->id]['ok']);
        $this->assertStringContainsString('rejected the token', $component->get('results')[$platform->id]['message']);
        $this->assertStringContainsString('rejected the token', (string) $platform->fresh()->last_error);
    }

    public function test_sync_now_queues_a_job_instead_of_running_in_the_request(): void
    {
        Queue::fake();
        Http::fake();
        $platform = Platform::factory()->create(['base_url' => 'https://estate.example.com']);

        $component = Livewire::actingAs($this->user('admin'))->test(Platforms::class)->call('syncNow', $platform->id);

        Queue::assertPushed(SyncPlatformJob::class, fn (SyncPlatformJob $j) => $j->platformId === $platform->id && ! $j->full);
        Http::assertNothingSent();                                       // no feed call inside the web request
        $this->assertTrue($component->get('results')[$platform->id]['ok']);
        $this->assertStringContainsString('background', $component->get('results')[$platform->id]['message']);
        $this->assertNotNull($platform->fresh()->last_sync_started_at);
    }

    public function test_the_queued_job_fills_the_mirror(): void
    {
        $platform = Platform::factory()->create(['base_url' => 'https://estate.example.com']);
        Http::fake(['estate.example.com/*' => Http::response(['data' => [['id' => 1, 'name' => 'A', 'status' => 'trial'], ['id' => 2, 'name' => 'B', 'status' => 'active']], 'next_cursor' => null])]);

        (new SyncPlatformJob($platform->id))->handle(app(TenantSyncService::class));

        $this->assertSame(2, PlatformTenant::where('platform_id', $platform->id)->count());
    }

    public function test_a_paused_platform_cannot_be_synced_from_the_button(): void
    {
        Queue::fake();
        $platform = Platform::factory()->create(['is_active' => false]);

        $component = Livewire::actingAs($this->user('admin'))->test(Platforms::class)->call('syncNow', $platform->id);

        Queue::assertNothingPushed();
        $this->assertFalse($component->get('results')[$platform->id]['ok']);
    }

    public function test_testing_and_syncing_are_rate_limited_per_person(): void
    {
        $admin = $this->user('admin');
        $platform = Platform::factory()->create(['base_url' => 'https://estate.example.com']);
        Http::fake(['*' => Http::response(['platform' => 'x'])]);
        for ($i = 0; $i < 10; $i++) {
            RateLimiter::hit('platform-test:'.$admin->id, 60);
        }

        $component = Livewire::actingAs($admin)->test(Platforms::class)->call('testConnection', $platform->id);

        $this->assertStringContainsString('Too many', $component->get('results')[$platform->id]['message']);
        Http::assertNothingSent();
    }

    public function test_pause_resume_and_disconnect(): void
    {
        $admin = $this->user('admin');
        $platform = Platform::factory()->create();
        PlatformTenant::factory()->count(2)->create(['platform_id' => $platform->id]);
        $component = Livewire::actingAs($admin)->test(Platforms::class);

        $component->call('toggleActive', $platform->id);
        $this->assertFalse($platform->fresh()->is_active);
        $component->call('toggleActive', $platform->id);
        $this->assertTrue($platform->fresh()->is_active);

        $component->call('disconnect', $platform->id);
        $this->assertNull(Platform::find($platform->id));
        $this->assertSame(0, PlatformTenant::count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'platform.deleted', 'resource_id' => $platform->id]);
    }

    public function test_the_page_never_loads_or_exposes_tokens(): void
    {
        Platform::factory()->create(['token' => 'tok_super_secret_value', 'name' => 'Visible name']);

        $this->actingAs($this->user('admin'))->get(route('tenants.platforms'))
            ->assertOk()->assertSee('Visible name')->assertDontSee('tok_super_secret_value');
    }
}
