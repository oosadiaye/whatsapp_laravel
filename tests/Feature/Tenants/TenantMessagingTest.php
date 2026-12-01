<?php

declare(strict_types=1);

namespace Tests\Feature\Tenants;

use App\Livewire\Tenants\TenantList;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Platform;
use App\Models\PlatformTenant;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class TenantMessagingTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Platform $platform;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->manager = User::factory()->create(['is_active' => true]);
        $this->manager->assignRole('manager');
        $this->platform = Platform::factory()->create(['name' => 'Estate', 'slug' => 'estate']);
    }

    private function tenant(array $over = []): PlatformTenant
    {
        return PlatformTenant::factory()->create(array_merge(['platform_id' => $this->platform->id], $over));
    }

    private function page(?User $as = null)
    {
        return Livewire::actingAs($as ?? $this->manager)->test(TenantList::class);
    }

    private function members(ContactGroup $group): array
    {
        return $group->contacts()->withoutGlobalScopes()->pluck('contacts.id')->sort()->values()->all();
    }

    public function test_selected_tenants_become_a_group_and_the_whatsapp_campaign_page_opens_with_it(): void
    {
        $a = $this->tenant(['owner_phone' => '08011111111', 'owner_email' => null, 'owner_name' => 'Ada']);
        $b = $this->tenant(['owner_phone' => '08022222222', 'owner_email' => null, 'owner_name' => 'Bola']);
        $this->tenant(['owner_phone' => '08033333333']);   // not selected

        $page = $this->page()->set('selected', [$a->id, $b->id])->call('messageSelected', 'whatsapp');

        $group = ContactGroup::firstWhere('user_id', $this->manager->id);
        $this->assertStringStartsWith('Tenants · Estate · selection', $group->name);
        $this->assertSame(2, $group->contact_count);
        $this->assertCount(2, $this->members($group));
        $page->assertRedirect(route('campaigns.create', ['group' => $group->id]));
        $this->assertSame(['2348011111111', '2348022222222'], Contact::where('user_id', $this->manager->id)->orderBy('phone')->pluck('phone')->all());
    }

    public function test_the_email_channel_opens_the_email_campaign_page(): void
    {
        $t = $this->tenant(['owner_email' => 'ada@example.com', 'owner_phone' => null]);

        $page = $this->page()->set('selected', [$t->id])->call('messageSelected', 'email');

        $group = ContactGroup::firstWhere('user_id', $this->manager->id);
        $page->assertRedirect(route('email-campaigns.create', ['group' => $group->id]));
    }

    public function test_tenants_without_contact_details_are_left_out_and_reported(): void
    {
        $ok = $this->tenant(['owner_phone' => '08011111111']);
        $none = $this->tenant(['owner_phone' => null, 'owner_email' => null]);

        $this->page()->set('selected', [$ok->id, $none->id])->call('messageSelected', 'whatsapp');

        $this->assertSame(1, ContactGroup::firstWhere('user_id', $this->manager->id)->contact_count);
        $this->assertStringContainsString('1 tenant had no phone or email and was left out', (string) session('success'));
    }

    public function test_when_nobody_can_be_reached_no_group_is_made_and_the_person_is_told(): void
    {
        $none = $this->tenant(['owner_phone' => null, 'owner_email' => null]);

        $this->page()->set('selected', [$none->id])->call('messageSelected', 'whatsapp')
            ->assertDispatched('notify', fn ($name, $p) => ($p['type'] ?? '') === 'error' && str_contains($p['message'], 'nobody to message'))
            ->assertNoRedirect();

        $this->assertSame(0, ContactGroup::count());
    }

    public function test_nothing_selected_is_refused_politely(): void
    {
        $this->page()->call('messageSelected', 'whatsapp')
            ->assertDispatched('notify', fn ($name, $p) => str_contains($p['message'], 'Tick at least one'))
            ->assertNoRedirect();
    }

    public function test_all_matching_the_filter_messages_exactly_that_set_and_names_the_group_after_it(): void
    {
        $this->tenant(['status' => 'trial', 'plan' => 'Starter', 'owner_phone' => '08011111111']);
        $this->tenant(['status' => 'trial', 'plan' => 'Starter', 'owner_phone' => '08022222222']);
        $this->tenant(['status' => 'active', 'plan' => 'Pro', 'owner_phone' => '08033333333']);
        $this->tenant(['status' => 'trial', 'plan' => 'Starter', 'owner_phone' => '08044444444', 'removed_remote_at' => now()]);   // gone from its platform

        $this->page()->set('status', 'trial')->call('selectAllMatching')->call('messageSelected', 'whatsapp');

        $group = ContactGroup::firstWhere('user_id', $this->manager->id);
        $this->assertStringStartsWith('Tenants · Estate · trial · ', $group->name);   // ends with the time it was made
        $this->assertSame(2, $group->contact_count);          // not the active one, not the removed one
    }

    public function test_removed_tenants_ticked_by_id_are_ignored(): void
    {
        $gone = $this->tenant(['owner_phone' => '08011111111', 'removed_remote_at' => now()]);
        $live = $this->tenant(['owner_phone' => '08022222222']);

        $this->page()->set('selected', [$gone->id, $live->id])->call('messageSelected', 'whatsapp');

        $this->assertSame(1, ContactGroup::firstWhere('user_id', $this->manager->id)->contact_count);
    }

    public function test_every_action_makes_a_new_group_so_an_earlier_campaign_audience_never_changes(): void
    {
        $a = $this->tenant(['owner_phone' => '08011111111']);
        $b = $this->tenant(['owner_phone' => '08022222222']);
        $page = $this->page();

        $page->set('selected', [$a->id])->call('messageSelected', 'whatsapp');
        $earlier = ContactGroup::first();
        $page->set('selected', [$a->id, $b->id])->call('messageSelected', 'whatsapp');

        $this->assertSame(2, ContactGroup::count());                       // not one group overwritten
        $this->assertSame(1, $earlier->fresh()->contact_count);            // the first audience is exactly what it was
        $this->assertSame(2, Contact::count());                            // contacts themselves are shared, not duplicated
    }

    public function test_messaging_never_re_points_the_platform_sync_link_to_the_owners_contact(): void
    {
        $platformOwner = User::factory()->create(['is_active' => true]);
        $mine = Contact::create(['user_id' => $platformOwner->id, 'phone' => '2348011111111', 'name' => 'Synced', 'is_active' => true]);
        $t = $this->tenant(['owner_phone' => '08011111111', 'contact_id' => $mine->id]);

        $this->page()->set('selected', [$t->id])->call('messageSelected', 'whatsapp');

        $this->assertSame($mine->id, $t->fresh()->contact_id);                       // unchanged
        $this->assertSame(2, Contact::where('phone', '2348011111111')->count());     // the manager got a copy of their own
    }

    public function test_a_person_without_the_campaign_permission_cannot_message_and_does_not_see_the_controls(): void
    {
        $role = Role::create(['name' => 'tenant_viewer', 'guard_name' => 'web']);
        $role->givePermissionTo('tenants.view');
        $viewer = User::factory()->create(['is_active' => true]);
        $viewer->assignRole($role);
        $t = $this->tenant(['owner_phone' => '08011111111']);

        $this->page($viewer)->assertSee($t->name)->assertDontSee('Select this page')
            ->set('selected', [$t->id])->call('messageSelected', 'whatsapp')->assertForbidden();
        $this->page($viewer)->call('messageSelected', 'email')->assertForbidden();

        $this->assertSame(0, ContactGroup::count());
    }

    public function test_an_unknown_channel_is_rejected(): void
    {
        $t = $this->tenant();

        $this->page()->set('selected', [$t->id])->call('messageSelected', 'sms')->assertStatus(422);
    }

    public function test_selection_helpers_and_filter_changes_clear_the_selection(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->tenant(['name' => sprintf('Tenant %02d', $i), 'owner_phone' => '0801000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT)]);
        }
        $this->tenant(['name' => 'Removed', 'removed_remote_at' => now()]);

        $page = $this->page()->call('selectPage');
        $this->assertCount(25, $page->get('selected'));
        $page->call('selectAllMatching')->assertSet('allMatching', true)->assertSet('selected', []);
        $page->assertSee('30 tenants selected');                       // the removed one is not counted

        $page->set('search', 'Tenant 0')->assertSet('allMatching', false)->assertSet('selected', []);
    }

    public function test_the_campaign_pages_tick_the_given_group_only_if_the_person_can_see_it(): void
    {
        $mine = ContactGroup::create(['user_id' => $this->manager->id, 'name' => 'Mine']);
        $other = User::factory()->create(['is_active' => true]);
        $theirs = ContactGroup::create(['user_id' => $other->id, 'name' => 'Theirs']);
        $restricted = User::factory()->create(['is_active' => true, 'restrict_to_own' => true]);
        $restricted->assignRole('manager');

        foreach (['campaigns.create', 'email-campaigns.create'] as $route) {
            $html = $this->actingAs($this->manager)->get(route($route, ['group' => $mine->id]))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/value="'.$mine->id.'"\s*checked/', $html, "$route should tick the group");

            $this->actingAs($this->manager)->get(route($route, ['group' => 'garbage']))->assertOk();
            $this->actingAs($this->manager)->get(route($route))->assertOk();

            // A restricted person cannot preselect somebody else's group (they cannot even see it).
            $theirHtml = $this->actingAs($restricted)->get(route($route, ['group' => $theirs->id]))->assertOk()->getContent();
            $this->assertDoesNotMatchRegularExpression('/value="'.$theirs->id.'"\s*checked/', $theirHtml);
        }
    }

    public function test_existing_campaign_forms_still_work_without_a_group(): void
    {
        $this->actingAs($this->manager)->get(route('campaigns.create'))->assertOk();
        $this->actingAs($this->manager)->get(route('email-campaigns.create'))->assertOk();
    }
}
