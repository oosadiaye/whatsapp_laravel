<?php

declare(strict_types=1);

namespace App\Support\Navigation;

use App\Models\User;

/**
 * The single list of modules ("apps") the home screen and the sidebar both read from.
 *
 * Adding a page means adding one NavPage here; the tile, the sidebar link, the permission check and the
 * "which module am I in" logic all follow. Permission rules are exactly the ones the old sidebar used.
 */
final class AppModules
{
    // Icon paths (Heroicons outline, 24px grid), shared by tiles and links.
    private const HOME = ['M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6'];

    private const CHAT = ['M2.25 12.76c0 1.6 1.123 2.994 2.707 3.227 1.068.157 2.148.279 3.238.364.466.037.893.281 1.153.671L12 21l2.652-3.978c.26-.39.687-.634 1.153-.67 1.09-.086 2.17-.208 3.238-.365 1.584-.233 2.707-1.626 2.707-3.228V6.741c0-1.602-1.123-2.995-2.707-3.228A48.394 48.394 0 0012 3c-2.392 0-4.744.175-7.043.513C3.373 3.746 2.25 5.14 2.25 6.741v6.018z'];

    private const SCREEN = ['M9 17.25v1.007a3 3 0 01-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0115 18.257V17.25m6-12V15a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 15V5.25m18 0A2.25 2.25 0 0018.75 3H5.25A2.25 2.25 0 003 5.25m18 0V12a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 12V5.25'];

    private const PHONE = ['M2.25 6.75c0 8.284 6.716 15 15 15h2.25a2.25 2.25 0 002.25-2.25v-1.372c0-.516-.351-.966-.852-1.091l-4.423-1.106c-.44-.11-.902.055-1.173.417l-.97 1.293c-.282.376-.769.542-1.21.38a12.035 12.035 0 01-7.143-7.143c-.162-.441.004-.928.38-1.21l1.293-.97c.363-.271.527-.734.417-1.173L6.963 3.102a1.125 1.125 0 00-1.091-.852H4.5A2.25 2.25 0 002.25 4.5v2.25z'];

    private const MIC = ['M12 18.75a6 6 0 006-6v-1.5m-6 7.5a6 6 0 01-6-6v-1.5m6 7.5v3.75m-3.75 0h7.5M12 15.75a3 3 0 01-3-3V4.5a3 3 0 116 0v8.25a3 3 0 01-3 3z'];

    private const MEGAPHONE = ['M10.34 15.84c-.688-.06-1.386-.09-2.09-.09H7.5a4.5 4.5 0 110-9h.75c.704 0 1.402-.03 2.09-.09m0 9.18c.253.962.584 1.892.985 2.783.247.55.06 1.21-.463 1.511l-.657.38c-.551.318-1.26.117-1.527-.461a20.845 20.845 0 01-1.44-4.282m3.102.069a18.03 18.03 0 01-.59-4.59c0-1.586.205-3.124.59-4.59m0 9.18a23.848 23.848 0 018.835 2.535M10.34 6.66a23.847 23.847 0 008.835-2.535m0 0A23.74 23.74 0 0018.795 3m.38 1.125a23.91 23.91 0 011.014 5.395m-1.014 8.855c-.118.38-.245.754-.38 1.125m.38-1.125a23.91 23.91 0 001.014-5.395m0-3.46c.495.413.811 1.035.811 1.73 0 .695-.316 1.317-.811 1.73m0-3.46a24.347 24.347 0 010 3.46'];

    private const DOCUMENT = ['M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z'];

    private const ENVELOPE = ['M21.75 6.75v10.5a2.25 2.25 0 01-2.25 2.25h-15a2.25 2.25 0 01-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25m19.5 0v.243a2.25 2.25 0 01-1.07 1.916l-7.5 4.615a2.25 2.25 0 01-2.36 0L3.32 8.91a2.25 2.25 0 01-1.07-1.916V6.75'];

    private const WINDOW = ['M3.75 6A2.25 2.25 0 016 3.75h12A2.25 2.25 0 0120.25 6v2.25H3.75V6zm0 4.5h16.5V18A2.25 2.25 0 0118 20.25H6A2.25 2.25 0 013.75 18v-7.5z'];

    private const LIST = ['M3.75 12h16.5m-16.5 3.75h16.5M3.75 19.5h16.5M5.625 4.5h12.75a1.875 1.875 0 010 3.75H5.625a1.875 1.875 0 010-3.75z'];

    private const INBOX = ['M2.25 13.5h3.86a2.25 2.25 0 012.012 1.244l.256.512a2.25 2.25 0 002.013 1.244h3.218a2.25 2.25 0 002.013-1.244l.256-.512a2.25 2.25 0 012.013-1.244h3.859m-19.5.338V18a2.25 2.25 0 002.25 2.25h15A2.25 2.25 0 0021.75 18v-4.162c0-.224-.034-.447-.1-.661L19.24 5.338a2.25 2.25 0 00-2.15-1.588H6.911a2.25 2.25 0 00-2.15 1.588L2.35 13.177a2.25 2.25 0 00-.1.661z'];

    private const PERSON = ['M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z'];

    private const GROUP = ['M18 18.72a9.094 9.094 0 003.741-.479 3 3 0 00-4.682-2.72m.94 3.198l.001.031c0 .225-.012.447-.037.666A11.944 11.944 0 0112 21c-2.17 0-4.207-.576-5.963-1.584A6.062 6.062 0 016 18.719m12 0a5.971 5.971 0 00-.941-3.197m0 0A5.995 5.995 0 0012 12.75a5.995 5.995 0 00-5.058 2.772m0 0a3 3 0 00-4.681 2.72 8.986 8.986 0 003.74.477m.94-3.197a5.971 5.971 0 00-.94 3.197M15 6.75a3 3 0 11-6 0 3 3 0 016 0zm6 3a2.25 2.25 0 11-4.5 0 2.25 2.25 0 014.5 0zm-13.5 0a2.25 2.25 0 11-4.5 0 2.25 2.25 0 014.5 0z'];

    private const PEOPLE = ['M15 19.128a9.38 9.38 0 002.625.372 9.337 9.337 0 004.121-.952 4.125 4.125 0 00-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 018.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0111.964-3.07M12 6.375a3.375 3.375 0 11-6.75 0 3.375 3.375 0 016.75 0zm8.25 2.25a2.625 2.625 0 11-5.25 0 2.625 2.625 0 015.25 0z'];

    private const CHECK = ['M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z'];

    private const SEARCH = ['M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z'];

    private const LINK = ['M13.19 8.688a4.5 4.5 0 011.242 7.244l-4.5 4.5a4.5 4.5 0 01-6.364-6.364l1.757-1.757m13.35-.622l1.757-1.757a4.5 4.5 0 00-6.364-6.364l-4.5 4.5a4.5 4.5 0 001.242 7.244'];

    private const CALENDAR = ['M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z'];

    private const BUILDING = ['M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 6.75h1.5m-1.5 3h1.5m-1.5 3h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21'];

    private const CLIPBOARD = ['M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4'];

    private const BOARDS = ['M4 5a1 1 0 011-1h14a1 1 0 011 1v14a1 1 0 01-1 1H5a1 1 0 01-1-1V5zm4 4h8m-8 4h8m-8 4h4'];

    private const BARS = ['M4 6h16M4 12h16M4 18h10'];

    private const CHART = ['M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 013 19.875v-6.75zM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V8.625zM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V4.125z'];

    private const COG = [
        'M9.594 3.94c.09-.542.56-.94 1.11-.94h2.593c.55 0 1.02.398 1.11.94l.213 1.281c.063.374.313.686.645.87.074.04.147.083.22.127.324.196.72.257 1.075.124l1.217-.456a1.125 1.125 0 011.37.49l1.296 2.247a1.125 1.125 0 01-.26 1.431l-1.003.827c-.293.24-.438.613-.431.992a6.759 6.759 0 010 .255c-.007.378.138.75.43.99l1.005.828c.424.35.534.954.26 1.43l-1.298 2.247a1.125 1.125 0 01-1.369.491l-1.217-.456c-.355-.133-.75-.072-1.076.124a6.57 6.57 0 01-.22.128c-.331.183-.581.495-.644.869l-.213 1.28c-.09.543-.56.941-1.11.941h-2.594c-.55 0-1.02-.398-1.11-.94l-.213-1.281c-.062-.374-.312-.686-.644-.87a6.52 6.52 0 01-.22-.127c-.325-.196-.72-.257-1.076-.124l-1.217.456a1.125 1.125 0 01-1.369-.49l-1.297-2.247a1.125 1.125 0 01.26-1.431l1.004-.827c.292-.24.437-.613.43-.992a6.932 6.932 0 010-.255c.007-.378-.138-.75-.43-.99l-1.004-.828a1.125 1.125 0 01-.26-1.43l1.297-2.247a1.125 1.125 0 011.37-.491l1.216.456c.356.133.751.072 1.076-.124.072-.044.146-.087.22-.128.332-.183.582-.495.644-.869l.214-1.281z',
        'M15 12a3 3 0 11-6 0 3 3 0 016 0z',
    ];

    private const TEAM = ['M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z'];

    private const WALLBOARD = ['M3.75 3v11.25A2.25 2.25 0 006 16.5h2.25M3.75 3h-1.5m1.5 0h16.5m0 0h1.5m-1.5 0v11.25A2.25 2.25 0 0118 16.5h-2.25m-7.5 0h7.5m-7.5 0l-1 3m8.5-3l1 3m0 0l.5 1.5m-.5-1.5h-9.5m0 0l-.5 1.5M9 11.25v1.5M12 9v3.75m3-6v6'];

    private const ID_CARD = ['M15 9h3.75M15 12h3.75M15 15h3.75M4.5 19.5h15a2.25 2.25 0 002.25-2.25V6.75A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25v10.5A2.25 2.25 0 004.5 19.5zm6-10.125a1.875 1.875 0 11-3.75 0 1.875 1.875 0 013.75 0zm1.294 6.336a6.721 6.721 0 01-3.17.789 6.721 6.721 0 01-3.168-.789 3.376 3.376 0 016.338 0z'];

    private const LOCK = ['M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z'];

    /**
     * Every module, in the order tiles are shown.
     *
     * @return list<NavModule>
     */
    public static function all(): array
    {
        return [
            new NavModule('dashboard', __('Dashboard'), 'indigo', self::HOME, [
                new NavPage(__('Dashboard'), 'dashboard', self::HOME, active: ['dashboard']),
            ]),

            new NavModule('inbox', __('Inbox & Calls'), 'green', self::CHAT, [
                new NavPage(__('Inbox'), 'conversations.index', self::CHAT, ['conversations.view_all', 'conversations.view_assigned'], ['conversations.*'], 'unread'),
                new NavPage(__('Call Workspace'), 'calls.workspace', self::SCREEN, ['conversations.view_all', 'conversations.view_assigned'], ['calls.workspace']),
                new NavPage(__('Call History'), 'calls.index', self::PHONE, ['conversations.view_all', 'conversations.view_assigned'], ['calls.index'], 'missed-calls'),
                new NavPage(__('Voicemail'), 'voicemails.index', self::MIC, ['conversations.view_all', 'conversations.view_assigned'], ['voicemails.*']),
            ], ['calls.*']),

            new NavModule('whatsapp', __('WhatsApp'), 'teal', self::MEGAPHONE, [
                new NavPage(__('Campaigns'), 'campaigns.index', self::MEGAPHONE, ['campaigns.view'], ['campaigns.*']),
                new NavPage(__('Templates'), 'templates.index', self::DOCUMENT, ['templates.view'], ['templates.*']),
            ]),

            new NavModule('email', __('Email'), 'blue', self::ENVELOPE, [
                new NavPage(__('Campaigns'), 'email-campaigns.index', self::ENVELOPE, ['email.view'], ['email-campaigns.*']),
                new NavPage(__('Templates'), 'email-templates.index', self::WINDOW, ['email.view'], ['email-templates.*']),
                new NavPage(__('Sequences'), 'email-sequences.index', self::LIST, ['email.view'], ['email-sequences.*']),
                new NavPage(__('Mailbox'), 'mailbox.inbox', self::INBOX, ['mailbox.view'], ['mailbox.*'], when: fn (): bool => (bool) config('mail_client.enabled')),
            ], ['email-suppressions.*']),

            new NavModule('audience', __('Audience'), 'violet', self::GROUP, [
                new NavPage(__('Contacts'), 'contacts.index', self::PERSON, ['contacts.view'], ['contacts.*']),
                new NavPage(__('Contact Groups'), 'groups.index', self::GROUP, ['groups.view'], ['groups.*']),
            ]),

            new NavModule('leads', __('Leads'), 'orange', self::PEOPLE, [
                new NavPage(__('Leads'), 'leads.index', self::PEOPLE, ['leads.view'], ['leads.*']),
                new NavPage(__('Replies & approvals'), 'lead-approvals.index', self::CHECK, ['leads.manage'], ['lead-approvals.*'], 'lead-attention'),
                new NavPage(__('Lead Profiles'), 'lead-profiles.index', self::SEARCH, ['leads.manage'], ['lead-profiles.*']),
                new NavPage(__('Lead Sources'), 'lead-sources.index', self::LINK, ['leads.manage'], ['lead-sources.*']),
            ]),

            new NavModule('meetings', __('Meetings'), 'rose', self::CALENDAR, [
                new NavPage(__('Meetings'), 'meetings.index', self::CALENDAR, ['meetings.view'], ['meetings.*'], 'meetings-today'),
            ], ['google.*']),

            new NavModule('tenants', __('Tenants'), 'amber', self::BUILDING, [
                new NavPage(__('All tenants'), 'tenants.index', self::BUILDING, ['tenants.view'], ['tenants.index']),
                new NavPage(__('Platforms'), 'tenants.platforms', self::LINK, ['tenants.view'], ['tenants.platforms']),
            ], ['tenants.*']),

            new NavModule('tasks', __('Tasks'), 'cyan', self::CLIPBOARD, [
                new NavPage(__('My tasks'), 'tasks.mine', self::CHECK, ['tasks.view'], ['tasks.mine'], 'tasks-open'),
                new NavPage(__('Board'), 'tasks.index', self::CLIPBOARD, ['tasks.view'], ['tasks.index', 'boards.*']),
                new NavPage(__('All Boards'), 'boards.index', self::BOARDS, ['tasks.view']),
                new NavPage(__('Team report'), 'tasks.report', self::CHART, ['tasks.report'], ['tasks.report*']),
                // Nested under tasks.view in the old sidebar: it needs both.
                new NavPage(__('Statuses'), 'task-statuses.index', self::BARS, ['tasks.status.manage'], ['task-statuses.*'], alsoRequires: ['tasks.view']),
            ], ['tasks.*']),

            new NavModule('reports', __('Reports'), 'pink', self::CHART, [
                new NavPage(__('Reports'), 'reports.index', self::CHART, ['reports.view'], ['reports.*']),
            ]),

            new NavModule('settings', __('Settings'), 'slate', self::COG, [
                new NavPage(__('Settings'), 'settings.index', self::COG, ['settings.view'], ['settings.*']),
            ]),

            new NavModule('team', __('Team & access'), 'steel', self::TEAM, [
                new NavPage(__('Team'), 'team.index', self::TEAM, ['team.view'], ['team.*']),
                new NavPage(__('Wallboard'), 'wallboard', self::WALLBOARD, ['team.view'], ['wallboard']),
                new NavPage(__('User monitor'), 'user-monitor', self::ID_CARD, ['team.view'], ['user-monitor']),
                new NavPage(__('Team access'), 'team-access.index', self::LOCK, ['users.scope'], ['team-access.*']),
                new NavPage(__('Users'), 'users.index', self::PEOPLE, ['users.view'], ['users.*']),
            ]),
        ];
    }

    /**
     * The modules this person has at least one page in.
     *
     * @return list<NavModule>
     */
    public static function visibleTo(?User $user): array
    {
        return array_values(array_filter(self::all(), fn (NavModule $module): bool => $module->isVisibleTo($user)));
    }

    /** The module the current page belongs to (and the person may see), or null on pages outside any module. */
    public static function current(?User $user, ?string $routeName): ?NavModule
    {
        foreach (self::visibleTo($user) as $module) {
            if ($module->owns($routeName)) {
                return $module;
            }
        }

        return null;
    }
}
