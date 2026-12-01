<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Seeds the four roles and all permissions used across the app.
 *
 * Idempotent — safe to re-run. firstOrCreate avoids duplicate role/permission
 * exceptions, and syncPermissions replaces the role's permission list rather
 * than appending so changes here propagate cleanly on re-seed.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        // Wipe spatie's role/permission cache so newly-created records are visible
        // immediately to every check that runs after this seeder.
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissions = $this->createPermissions();
        $this->createRoles($permissions);
        $this->upgradeAdminUser();
    }

    /**
     * Create every permission we'll check anywhere in the app.
     * Naming convention: `<resource>.<action>` so spatie's Blade `@can('users.create')` reads naturally.
     *
     * @return array<string>
     */
    private function createPermissions(): array
    {
        $perms = [
            // User management
            'users.view',
            'users.create',
            'users.edit',
            'users.delete',
            // Switch "only see their own records" on or off for the people below a manager. A
            // manager gets this without any of the user-management permissions above.
            'users.scope',

            // Note: the WhatsApp number is single-instance now and configured
            // on the Settings page — the old instances.* permissions were
            // removed when the multi-instance CRUD was collapsed.

            // Contacts + groups
            'contacts.view',
            'contacts.create',
            'contacts.edit',
            'contacts.delete',
            'contacts.import',
            'groups.view',
            'groups.create',
            'groups.edit',
            'groups.delete',

            // Templates
            'templates.view',
            'templates.create',
            'templates.edit',
            'templates.delete',
            'templates.sync',
            'templates.submit',

            // Campaigns
            'campaigns.view',
            'campaigns.create',
            'campaigns.edit',
            'campaigns.delete',
            'campaigns.launch',
            'campaigns.cancel',

            // Email campaigns (bulk email to prospects)
            'email.view',
            'email.create',
            'email.edit',
            'email.delete',
            'email.send',

            // Conversations / chat (Phases 13-14)
            'conversations.view_all',     // see everyone's chats
            'conversations.view_assigned', // see only assigned-to-me
            'conversations.reply',
            'conversations.assign',        // route a chat to a staff member
            'conversations.call',          // initiate voice calls (legacy gate — kept
            // for the conversation-page Call button)

            // Voice calls (feature-scoped) — the Call Workspace, history,
            // voicemail, and the workspace dial pad. calls.view = access the
            // voice surfaces; calls.dial = place an outbound PSTN call. Added so
            // "calls" is a distinct feature you can grant like whatsapp/email,
            // not only via conversations.*.
            'calls.view',
            'calls.dial',

            // Settings
            'settings.view',
            'settings.edit',

            // Team-load dashboard (Phase 15) — separate from users.* so
            // managers can see team load without gaining user-CRUD access.
            // Granted to super_admin (via "all"), admin (via diff-allow),
            // and manager (via diff-allow — manager exclusion list does
            // NOT contain 'team.view', so it's included by default).
            // Explicitly NOT granted to agent (their syncPermissions is
            // an allowlist; we don't add team.view there).
            'team.view',

            // Reports & Health page (ReportController). The /reports route is gated
            // on reports.view, but the permission was never created — so the page
            // 403'd for EVERYONE, including super_admin (L1). Granted to
            // super_admin (via "all"), admin and manager (not in their exclusion
            // lists); agent's allowlist omits it, so it stays manager+.
            'reports.view',

            // Per-employee email client (mailbox.*), DELIBERATELY separate from
            // the bulk-campaign email.* perms. Default visibility is PRIVATE
            // per-user (inverse of conversations.*): mailbox.view = use your OWN
            // mailbox; view_all = read the team's inboxes (sensitive — kept to
            // super_admin/admin); admin = manage other users' accounts.
            'mailbox.view',
            'mailbox.view_all',
            'mailbox.admin',

            // Task management (Trello-style board). Split create/edit because
            // moving a card between columns is an EDIT, not a create — a
            // read-only agent can still be given tasks.view + tasks.create
            // (own their own cards) without letting them shuffle the team's
            // board. tasks.delete is separate for the same reason.
            'tasks.view',
            'tasks.create',
            'tasks.edit',
            'tasks.delete',

            // Reshaping the board's vocabulary (adding/renaming/retiring a
            // column) is a structural, admin-level action — deliberately NOT
            // in the agent allowlist below, so agents work cards rather than
            // redefine what stages exist.
            'tasks.status.manage',

            // Board reporting (/boards/{board}/report). Separate from tasks.view
            // because the page reports on the *team* — per-person load, how long
            // work sits in a column — which is a manager's view rather than the
            // board. In $allPermissions, so manager and up get it; the agent
            // allowlist below omits it, so agents work cards without being handed
            // a view of everyone's workload.
            'tasks.report',

            // AI lead CRM. view = see leads and their pipeline; manage = create lead
            // profiles, store platform API keys, run pulls and the kill switch.
            // Both are in $allPermissions (admin + manager); the agent allowlist omits them.
            'leads.view',
            'leads.manage',

            // Meetings & calendar. view = see the calendar (your own meetings and tasks);
            // create = schedule and edit your own meetings; manage_all = see everyone's meetings
            // and edit/cancel/schedule on behalf of others. In $allPermissions (admin, manager);
            // the user role and the agent allowlist below omit manage_all.
            'meetings.view',
            'meetings.create',
            'meetings.manage_all',

            // Tenants module (other SaaS platforms' tenants). view = see the directory and message tenants through the
            // existing campaign tools; manage = connect/edit/disconnect platforms and run syncs. Both are in
            // $allPermissions (admin, manager) and excluded from the user role below; the agent allowlist omits them.
            'tenants.view',
            'tenants.manage',
        ];

        foreach ($perms as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        return $perms;
    }

    /**
     * Create the four roles and assign their permission sets.
     *
     * @param  array<string>  $allPermissions
     */
    private function createRoles(array $allPermissions): void
    {
        // Super admin: everything.
        $superAdmin = Role::firstOrCreate(['name' => User::ROLE_SUPER_ADMIN, 'guard_name' => 'web']);
        $superAdmin->syncPermissions($allPermissions);

        // Admin: same as super_admin minus user create/delete.
        $admin = Role::firstOrCreate(['name' => User::ROLE_ADMIN, 'guard_name' => 'web']);
        $admin->syncPermissions(array_diff($allPermissions, [
            'users.create',
            'users.delete',
        ]));

        // Manager: full operational access but no user management, and no
        // reading other people's private inboxes / managing their accounts
        // (mailbox.view_all/admin stay super_admin+admin only). Managers still
        // get mailbox.view for their OWN mailbox.
        $manager = Role::firstOrCreate(['name' => User::ROLE_MANAGER, 'guard_name' => 'web']);
        $manager->syncPermissions(array_diff($allPermissions, [
            'users.view',
            'users.create',
            'users.edit',
            'users.delete',
            'mailbox.view_all',
            'mailbox.admin',
        ]));

        // User: every operational feature, but a workspace of their own. Their data is narrowed to
        // records they created by User::restrict_to_own (on by default for this role, switchable by
        // a manager). No people management, settings, team-wide reports, other people's inboxes or
        // other people's chats.
        $user = Role::firstOrCreate(['name' => User::ROLE_USER, 'guard_name' => 'web']);
        $user->syncPermissions(array_diff($allPermissions, [
            'users.view',
            'users.create',
            'users.edit',
            'users.delete',
            'users.scope',
            'settings.view',
            'settings.edit',
            'team.view',
            'reports.view',
            'tasks.report',
            'tasks.status.manage',
            'mailbox.view_all',
            'mailbox.admin',
            'conversations.view_all',
            // A workspace of their own: no seeing or editing other people's meetings.
            'meetings.manage_all',
            // Other platforms' tenant data is a team-level view, not part of a personal workspace.
            'tenants.view',
            'tenants.manage',
        ]));

        // Agent (support staff): contacts + assigned conversations only.
        $agent = Role::firstOrCreate(['name' => User::ROLE_AGENT, 'guard_name' => 'web']);
        $agent->syncPermissions([
            'contacts.view',
            'contacts.create',
            'contacts.edit',
            'contacts.import',
            'groups.view',
            'templates.view',
            'campaigns.view',
            'conversations.view_assigned',
            'conversations.reply',
            // Phase 18 — agents need this to use the Call button on the
            // conversation page (server-side gate on the /calls/outbound
            // route). Without it agents see the button but POSTing returns 403.
            'conversations.call',
            // Voice: agents work the call workspace and place outbound calls.
            'calls.view',
            'calls.dial',
            // Own mailbox only (never view_all/admin).
            'mailbox.view',
            // Task board: agents see the board and create their own cards,
            // but do NOT get tasks.edit (reordering/shuffling the shared
            // board) or tasks.delete, nor tasks.status.manage (changing which
            // stages exist is an admin action).
            'tasks.view',
            'tasks.create',
            // Own calendar: see it and schedule their own meetings, never other people's.
            'meetings.view',
            'meetings.create',
        ]);
    }

    /**
     * Promote the default seeded admin user to super_admin role.
     * Safe to re-run — assignRole is idempotent.
     */
    private function upgradeAdminUser(): void
    {
        $admin = User::where('email', 'admin@blastiq.com')->first();
        if ($admin) {
            $admin->assignRole(User::ROLE_SUPER_ADMIN);
            $admin->update(['is_active' => true]);
        }
    }
}
