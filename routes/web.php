<?php

use App\Http\Controllers\AfricasTalkingWebhookController;
use App\Http\Controllers\BoardController;
use App\Http\Controllers\BoardReportController;
use App\Http\Controllers\TeamTaskReportController;
use App\Http\Controllers\CallController;
use App\Http\Controllers\CampaignController;
use App\Http\Controllers\CloudWebhookController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\ContactGroupController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EmailAccountController;
use App\Http\Controllers\EmailCampaignController;
use App\Http\Controllers\EmailSequenceController;
use App\Http\Controllers\EmailSuppressionController;
use App\Http\Controllers\EmailTemplateController;
use App\Http\Controllers\EmailTrackingController;
use App\Http\Controllers\EmailWebhookController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\LeadProfileController;
use App\Http\Controllers\LeadSourceSettingsController;
use App\Http\Controllers\MailboxController;
use App\Http\Controllers\MyTasksController;
use App\Http\Controllers\GoogleCalendarController;
use App\Http\Controllers\TenantController;
use App\Http\Controllers\MeetingController;
use App\Http\Controllers\MeetingResponseController;
use App\Http\Controllers\MessageTemplateController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SequenceTrackingController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TaskStatusController;
use App\Http\Controllers\TeamLoadController;
use App\Http\Controllers\UnsubscribeController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VoicemailController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route('home');
});

// Provider webhooks — unauthenticated by nature, so hardened with an abuse
// rate-limit + an optional source-IP allowlist (config/voice.php). CSRF is
// excluded in bootstrap/app.php; SubstituteBindings still resolves {instance}.
Route::middleware([
    'webhook.allowed-ips',
    'throttle:'.((int) config('voice.webhook_rate_limit', 600)).',1',
])->group(function () {
    // Meta Cloud API per-instance webhook (verify GET + events POST).
    Route::get('/webhooks/whatsapp/{instance}', [CloudWebhookController::class, 'verify'])
        ->name('webhook.cloud.verify');
    Route::post('/webhooks/whatsapp/{instance}', [CloudWebhookController::class, 'handle'])
        ->name('webhook.cloud.handle');

    // Africa's Talking voice webhook (Phase 18). The optional {secret} path
    // segment authenticates the callback (AT voice callbacks are unsigned) —
    // see config voice.at_webhook_secret.
    Route::post('/webhooks/africastalking/voice/{secret?}', [AfricasTalkingWebhookController::class, 'handle'])
        ->name('webhook.africastalking.voice');

    // Provider bounce/complaint ingestion → auto-suppression. The {secret} path
    // segment authenticates (fail-closed 404 until services.email_webhooks.secret
    // is set); {provider} selects the parser (e.g. postmark).
    Route::post('/webhooks/email/{provider}/{secret}', [EmailWebhookController::class, 'handle'])
        ->name('webhook.email');
});

// Public one-click email unsubscribe. Signed URL (tamper-proof); every campaign
// email footer links here + a List-Unsubscribe header. GET for the footer link,
// POST for RFC 8058 one-click (CSRF-exempt in bootstrap/app.php). No auth —
// recipients aren't users.
Route::match(['get', 'post'], '/email/unsubscribe', [UnsubscribeController::class, 'show'])
    ->middleware('signed')
    ->name('email.unsubscribe');

// Public accept / decline for a meeting invitation. The per-person 40-char token is the credential (no login:
// invitees can be clients). GET only shows; POST records, so mail-scanner link prefetch cannot answer for anyone.
Route::get('/meetings/respond/{token}', [MeetingResponseController::class, 'show'])
    ->middleware('throttle:30,1')->name('meetings.respond.show');
Route::post('/meetings/respond/{token}', [MeetingResponseController::class, 'store'])
    ->middleware('throttle:30,1')->name('meetings.respond.store');

// Open-tracking pixel (signed per-recipient). Returns a 1x1 GIF and records the
// open. No auth — recipients aren't users.
Route::get('/email/open/{log}', [EmailTrackingController::class, 'open'])
    ->middleware('signed')
    ->name('email.open');

// Sequence open-tracking pixel + unsubscribe (signed per sequence recipient).
// Same trust model as the campaign equivalents: a tamper-proof URL, no user auth
// (recipients aren't app users). POST is CSRF-exempt in bootstrap/app.php for
// RFC 8058 one-click.
Route::get('/email/sequence-open/{recipient}', [SequenceTrackingController::class, 'open'])
    ->middleware('signed')
    ->name('email.sequence-open');
Route::get('/email/sequence-click/{recipient}', [SequenceTrackingController::class, 'click'])
    ->middleware('signed')
    ->name('email.sequence-click');
Route::match(['get', 'post'], '/email/sequence-unsubscribe/{recipient}', [SequenceTrackingController::class, 'unsubscribe'])
    ->middleware('signed')
    ->name('email.sequence-unsubscribe');

// Lead outreach unsubscribe (signed per lead). Recipients are strangers, not app users.
Route::get('/email/lead-unsubscribe/{lead}', [\App\Http\Controllers\LeadUnsubscribeController::class, 'confirm'])
    ->middleware('signed')
    ->name('email.lead-unsubscribe');
Route::post('/email/lead-unsubscribe/{lead}', [\App\Http\Controllers\LeadUnsubscribeController::class, 'unsubscribe'])
    ->middleware('signed');

// Authenticated routes — role/permission gates per resource group
Route::middleware(['auth', 'verified'])->group(function () {

    // Home screen (the module tiles), dashboard + profile — anyone logged in
    Route::get('/home', \App\Http\Controllers\HomeController::class)->name('home');
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // ─── Mailbox: per-employee email client (plan B2+) ─────────────────────
    // Whole feature gated by config('mail_client.enabled') (404 when off) +
    // mailbox.view. A user manages their OWN accounts (see controller guards).
    Route::middleware(['mailbox.enabled', 'permission:mailbox.view'])->group(function () {
        Route::get('/mailbox', [MailboxController::class, 'inbox'])->name('mailbox.inbox');
        Route::get('/mailbox/attachments/{attachment}', [MailboxController::class, 'downloadAttachment'])->name('mailbox.attachments.download');
        Route::get('/mailbox/accounts', [EmailAccountController::class, 'index'])->name('mailbox.accounts.index');
        Route::get('/mailbox/accounts/connect', [EmailAccountController::class, 'create'])->name('mailbox.accounts.create');
        Route::post('/mailbox/accounts', [EmailAccountController::class, 'store'])->name('mailbox.accounts.store');
        Route::get('/mailbox/accounts/{account}/edit', [EmailAccountController::class, 'edit'])->name('mailbox.accounts.edit');
        Route::put('/mailbox/accounts/{account}', [EmailAccountController::class, 'update'])->name('mailbox.accounts.update');
        Route::put('/mailbox/accounts/{account}/signature', [EmailAccountController::class, 'updateSignature'])->name('mailbox.accounts.signature');
        Route::put('/mailbox/accounts/{account}/sync-interval', [EmailAccountController::class, 'updateSyncInterval'])->name('mailbox.accounts.sync-interval');
        Route::delete('/mailbox/accounts/{account}', [EmailAccountController::class, 'destroy'])->name('mailbox.accounts.destroy');
    });

    // Single-instance app: the one WhatsApp number is configured on the
    // Settings page (SettingsController::upsertWhatsAppInstance). The old
    // multi-instance CRUD routes (/instances*) were removed in the unify.

    // ─── Contact Groups ────────────────────────────────────────────────────
    Route::middleware('permission:groups.view')->group(function () {
        Route::get('/groups', [ContactGroupController::class, 'index'])->name('groups.index');
        Route::get('/groups/{group}', [ContactGroupController::class, 'show'])->name('groups.show');
    });
    Route::middleware('permission:groups.create')->group(function () {
        Route::post('/groups', [ContactGroupController::class, 'store'])->name('groups.store');
    });
    Route::middleware('permission:groups.edit')->group(function () {
        Route::put('/groups/{group}', [ContactGroupController::class, 'update'])->name('groups.update');
    });
    Route::middleware('permission:groups.delete')->group(function () {
        Route::delete('/groups/{group}', [ContactGroupController::class, 'destroy'])->name('groups.destroy');
    });

    // ─── Contacts ──────────────────────────────────────────────────────────
    // import comes before any /contacts/{contact} parameter routes.
    Route::middleware('permission:contacts.import')->group(function () {
        Route::get('/contacts/import', [ContactController::class, 'importForm'])->name('contacts.import');
        Route::post('/contacts/import', [ContactController::class, 'importProcess'])->name('contacts.importProcess');
        // Sample CSV with the four columns the import job consumes. Kept
        // under the same contacts.import permission gate — anyone who can
        // import can see the template; users without import permission
        // shouldn't be probing the column spec.
        Route::get('/contacts/import/template', [ContactController::class, 'downloadTemplate'])->name('contacts.importTemplate');
    });
    Route::middleware('permission:contacts.view')->group(function () {
        Route::get('/contacts', [ContactController::class, 'index'])->name('contacts.index');
        Route::get('/groups/{group}/export', [ContactController::class, 'exportGroup'])->name('contacts.exportGroup');
    });
    Route::middleware('permission:contacts.edit')->group(function () {
        Route::get('/contacts/{contact}/edit', [ContactController::class, 'edit'])->name('contacts.edit');
        Route::put('/contacts/{contact}', [ContactController::class, 'update'])->name('contacts.update');
    });
    Route::middleware('permission:contacts.delete')->group(function () {
        Route::delete('/contacts/{contact}', [ContactController::class, 'destroy'])->name('contacts.destroy');
    });

    // ─── Message Templates ─────────────────────────────────────────────────
    // Static segments (sync, create) come before {template} wildcards so
    // /templates/create doesn't get matched as /templates/{template=create}.
    Route::middleware('permission:templates.sync')->group(function () {
        Route::post('/templates/sync', [MessageTemplateController::class, 'sync'])->name('templates.sync');
    });
    Route::middleware('permission:templates.create')->group(function () {
        Route::get('/templates/create', [MessageTemplateController::class, 'create'])->name('templates.create');
        Route::post('/templates', [MessageTemplateController::class, 'store'])->name('templates.store');
    });
    Route::middleware('permission:templates.view')->group(function () {
        Route::get('/templates', [MessageTemplateController::class, 'index'])->name('templates.index');
    });
    Route::middleware('permission:templates.submit')->group(function () {
        Route::post('/templates/{template}/submit', [MessageTemplateController::class, 'submitToMeta'])->name('templates.submit');
    });
    Route::middleware('permission:templates.edit')->group(function () {
        Route::get('/templates/{template}/edit', [MessageTemplateController::class, 'edit'])->name('templates.edit');
        Route::put('/templates/{template}', [MessageTemplateController::class, 'update'])->name('templates.update');
        Route::patch('/templates/{template}', [MessageTemplateController::class, 'update']);
    });
    Route::middleware('permission:templates.view')->group(function () {
        Route::get('/templates/{template}', [MessageTemplateController::class, 'show'])->name('templates.show');
    });
    Route::middleware('permission:templates.delete')->group(function () {
        Route::delete('/templates/{template}', [MessageTemplateController::class, 'destroy'])->name('templates.destroy');
    });

    // ─── Campaigns ─────────────────────────────────────────────────────────
    // /campaigns/create before /campaigns/{campaign} (same routing rule).
    Route::middleware('permission:campaigns.create')->group(function () {
        Route::get('/campaigns/create', [CampaignController::class, 'create'])->name('campaigns.create');
        Route::post('/campaigns', [CampaignController::class, 'store'])->name('campaigns.store');
        Route::post('/campaigns/{campaign}/clone', [CampaignController::class, 'clone'])->name('campaigns.clone');
    });
    Route::middleware('permission:campaigns.view')->group(function () {
        Route::get('/campaigns', [CampaignController::class, 'index'])->name('campaigns.index');
        Route::get('/campaigns/{campaign}', [CampaignController::class, 'show'])->name('campaigns.show');
        Route::get('/campaigns/{campaign}/export', [CampaignController::class, 'exportLogs'])->name('campaigns.exportLogs');
    });
    Route::middleware('permission:campaigns.edit')->group(function () {
        Route::get('/campaigns/{campaign}/edit', [CampaignController::class, 'edit'])->name('campaigns.edit');
        Route::put('/campaigns/{campaign}', [CampaignController::class, 'update'])->name('campaigns.update');
    });
    Route::middleware('permission:campaigns.launch')->group(function () {
        Route::post('/campaigns/{campaign}/launch', [CampaignController::class, 'launch'])->name('campaigns.launch');
        Route::post('/campaigns/{campaign}/pause', [CampaignController::class, 'pause'])->name('campaigns.pause');
        Route::post('/campaigns/{campaign}/resume', [CampaignController::class, 'resume'])->name('campaigns.resume');
    });
    Route::middleware('permission:campaigns.cancel')->group(function () {
        Route::post('/campaigns/{campaign}/cancel', [CampaignController::class, 'cancel'])->name('campaigns.cancel');
        // Bulk-cancel all QUEUED + RUNNING campaigns owned by the current user.
        // Useful when the queue worker has been down and a backlog of campaigns
        // is stuck — one click clears the lot.
        Route::post('/campaigns/clear-queue', [CampaignController::class, 'clearQueue'])->name('campaigns.clearQueue');
    });
    Route::middleware('permission:campaigns.delete')->group(function () {
        // Bulk-destroy MUST be declared BEFORE the wildcard {campaign} route,
        // otherwise Laravel matches /campaigns/bulk-delete to {campaign}=bulk-delete
        // and 404s. Same lesson as the /contacts/import vs /contacts/{contact}
        // ordering on line 74-78.
        Route::post('/campaigns/bulk-delete', [CampaignController::class, 'bulkDestroy'])->name('campaigns.bulkDestroy');
        Route::delete('/campaigns/{campaign}', [CampaignController::class, 'destroy'])->name('campaigns.destroy');
    });

    // ─── Email Campaigns (bulk email to prospects) ─────────────────────────
    // Static routes before {emailCampaign} wildcards.
    Route::middleware('permission:email.create')->group(function () {
        Route::get('/email-campaigns/create', [EmailCampaignController::class, 'create'])->name('email-campaigns.create');
        Route::post('/email-campaigns', [EmailCampaignController::class, 'store'])->name('email-campaigns.store');
    });
    Route::middleware('permission:email.view')->group(function () {
        // Suppression list — before the {emailCampaign} wildcard.
        Route::get('/email-campaigns/suppressions', [EmailSuppressionController::class, 'index'])->name('email-suppressions.index');
        Route::get('/email-campaigns', [EmailCampaignController::class, 'index'])->name('email-campaigns.index');
        Route::get('/email-campaigns/{emailCampaign}', [EmailCampaignController::class, 'show'])->name('email-campaigns.show');
    });
    Route::middleware('permission:email.edit')->group(function () {
        Route::post('/email-campaigns/suppressions', [EmailSuppressionController::class, 'store'])->name('email-suppressions.store');
        Route::delete('/email-campaigns/suppressions/{suppression}', [EmailSuppressionController::class, 'destroy'])->name('email-suppressions.destroy');
    });
    Route::middleware('permission:email.edit')->group(function () {
        Route::get('/email-campaigns/{emailCampaign}/edit', [EmailCampaignController::class, 'edit'])->name('email-campaigns.edit');
        Route::put('/email-campaigns/{emailCampaign}', [EmailCampaignController::class, 'update'])->name('email-campaigns.update');
    });
    Route::middleware('permission:email.send')->group(function () {
        Route::post('/email-campaigns/{emailCampaign}/launch', [EmailCampaignController::class, 'launch'])->name('email-campaigns.launch');
        Route::post('/email-campaigns/{emailCampaign}/pause', [EmailCampaignController::class, 'pause'])->name('email-campaigns.pause');
        Route::post('/email-campaigns/{emailCampaign}/resume', [EmailCampaignController::class, 'resume'])->name('email-campaigns.resume');
        Route::post('/email-campaigns/{emailCampaign}/cancel', [EmailCampaignController::class, 'cancel'])->name('email-campaigns.cancel');
    });
    Route::middleware('permission:email.delete')->group(function () {
        Route::delete('/email-campaigns/{emailCampaign}', [EmailCampaignController::class, 'destroy'])->name('email-campaigns.destroy');
    });

    // ─── Reports & Health ────────────────────────────────────────────────
    Route::middleware('permission:reports.view')->group(function () {
        Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    });

    // ─── Email Sequences (cold email / follow-up automation) ─────────────
    Route::middleware('permission:email.view')->group(function () {
        Route::get('/email-sequences', [EmailSequenceController::class, 'index'])->name('email-sequences.index');
        Route::get('/email-sequences/create', [EmailSequenceController::class, 'create'])->name('email-sequences.create');
        Route::get('/email-sequences/{emailSequence}/edit', [EmailSequenceController::class, 'edit'])->name('email-sequences.edit');
    });
    Route::middleware('permission:email.create')->group(function () {
        Route::post('/email-sequences', [EmailSequenceController::class, 'store'])->name('email-sequences.store');
    });
    Route::middleware('permission:email.edit')->group(function () {
        Route::put('/email-sequences/{emailSequence}', [EmailSequenceController::class, 'update'])->name('email-sequences.update');
        Route::post('/email-sequences/{emailSequence}/steps', [EmailSequenceController::class, 'storeStep'])->name('email-sequences.steps.store');
        Route::put('/email-sequences/{emailSequence}/steps/{step}', [EmailSequenceController::class, 'updateStep'])->name('email-sequences.steps.update');
        Route::delete('/email-sequences/{emailSequence}/steps/{step}', [EmailSequenceController::class, 'deleteStep'])->name('email-sequences.steps.destroy');
        Route::post('/email-sequences/{emailSequence}/enroll', [EmailSequenceController::class, 'enroll'])->name('email-sequences.enroll');
    });
    Route::middleware('permission:email.send')->group(function () {
        Route::post('/email-sequences/{emailSequence}/launch', [EmailSequenceController::class, 'launch'])->name('email-sequences.launch');
        Route::post('/email-sequences/{emailSequence}/pause', [EmailSequenceController::class, 'pause'])->name('email-sequences.pause');
        Route::post('/email-sequences/{emailSequence}/cancel', [EmailSequenceController::class, 'cancel'])->name('email-sequences.cancel');
    });
    Route::middleware('permission:email.delete')->group(function () {
        Route::delete('/email-sequences/{emailSequence}', [EmailSequenceController::class, 'destroy'])->name('email-sequences.destroy');
    });

    // ─── Email Templates ───────────────────────────────────────────────────
    // The team's OWN reusable email designs (built here) — not to be confused
    // with the Meta-synced WhatsApp message templates under /templates.
    // Static /create precedes the {emailTemplate} wildcard routes.
    Route::middleware('permission:email.view')->group(function () {
        Route::get('/email-templates', [EmailTemplateController::class, 'index'])->name('email-templates.index');
    });
    Route::middleware('permission:email.create')->group(function () {
        Route::get('/email-templates/create', [EmailTemplateController::class, 'create'])->name('email-templates.create');
        Route::post('/email-templates', [EmailTemplateController::class, 'store'])->name('email-templates.store');
    });
    Route::middleware('permission:email.edit')->group(function () {
        Route::get('/email-templates/{emailTemplate}/edit', [EmailTemplateController::class, 'edit'])->name('email-templates.edit');
        Route::put('/email-templates/{emailTemplate}', [EmailTemplateController::class, 'update'])->name('email-templates.update');
    });
    Route::middleware('permission:email.delete')->group(function () {
        Route::delete('/email-templates/{emailTemplate}', [EmailTemplateController::class, 'destroy'])->name('email-templates.destroy');
    });

    // ─── Conversations / Chat (Phase 13/14) ────────────────────────────────
    Route::middleware('role_or_permission:conversations.view_all|conversations.view_assigned')->group(function () {
        Route::get('/conversations', [ConversationController::class, 'index'])->name('conversations.index');
        Route::get('/conversations/{conversation}', [ConversationController::class, 'show'])->name('conversations.show');
        Route::get('/conversations/messages/{message}/media', [ConversationController::class, 'downloadMedia'])->name('conversations.media');
    });

    // ─── Calls feed + Workspace (Phase 15 / 20) ────────────────────────────
    Route::middleware('role_or_permission:conversations.view_all|conversations.view_assigned')->group(function () {
        Route::get('/calls', [CallController::class, 'index'])
            ->name('calls.index');
        // Unified agent Call Workspace: live call + queue/history + AI/notes panel.
        Route::get('/workspace', [CallController::class, 'workspace'])
            ->name('calls.workspace');
        // Stream a call recording (private disk, per-call access checked in the action).
        Route::get('/calls/{call}/recording', [CallController::class, 'downloadRecording'])
            ->name('calls.recording.download');
        // Voicemail inbox (inbound callers who left a message).
        Route::get('/voicemails', [VoicemailController::class, 'index'])
            ->name('voicemails.index');
        // Auth-gated recording proxy — never exposes the raw AT URL to the browser.
        Route::get('/voicemails/{voicemail}/recording', [VoicemailController::class, 'download'])
            ->name('voicemails.download');
        Route::post('/voicemails/{voicemail}/heard', [VoicemailController::class, 'markHeard'])
            ->name('voicemails.markHeard');
    });
    Route::middleware('permission:conversations.reply')->group(function () {
        Route::post('/conversations/{conversation}/reply', [ConversationController::class, 'reply'])->name('conversations.reply');

        // Phase 17 — inbound call browser answer
        Route::post('/calls/{call}/claim', [CallController::class, 'claim'])->name('calls.claim');
        Route::post('/calls/{call}/answer', [CallController::class, 'answer'])->name('calls.answer');
        Route::post('/calls/{call}/decline', [CallController::class, 'decline'])->name('calls.decline');
        Route::post('/calls/{call}/hangup', [CallController::class, 'hangup'])->name('calls.hangup');
        Route::post('/calls/{call}/quality', [CallController::class, 'quality'])->name('calls.quality');

        // Phase 20 — Call Workspace: upload recording for AI analysis + log notes.
        Route::post('/calls/{call}/recording', [CallController::class, 'storeRecording'])->name('calls.recording.store');
        Route::post('/calls/{call}/notes', [CallController::class, 'storeNote'])->name('calls.notes.store');
        // Blind transfer to another agent or a PSTN number.
        Route::post('/calls/{call}/transfer', [CallController::class, 'transfer'])->name('calls.transfer');
    });
    Route::middleware('permission:conversations.reply')->group(function () {
        Route::post('/contacts/{contact}/chat', [ContactController::class, 'startChat'])
            ->name('contacts.startChat');
    });
    Route::middleware('permission:conversations.assign')->group(function () {
        Route::post('/conversations/{conversation}/assign', [ConversationController::class, 'assign'])->name('conversations.assign');
    });
    Route::middleware('permission:conversations.call')->group(function () {
        Route::post('/conversations/{conversation}/call', [ConversationController::class, 'initiateCall'])->name('conversations.initiateCall');
        Route::post('/conversations/{conversation}/calls/{call}/end', [ConversationController::class, 'endCall'])->name('conversations.endCall');

        // Phase 18 — outbound PSTN dial via Africa's Talking
        Route::post('/calls/outbound', [CallController::class, 'placeOutbound'])
            ->name('calls.outbound');
    });
    // Workspace dial pad — dial a raw number or a chosen contact (feature-scoped
    // calls.dial permission). Resolves the destination + hands off to the
    // conversation page, which places the call through the softphone.
    Route::middleware('permission:calls.dial')->group(function () {
        Route::post('/calls/dial', [CallController::class, 'dial'])->name('calls.dial');
        // Lazy contact list for the Quick Dial picker. Loaded on demand (modal
        // open) instead of serialized into every workspace page load.
        Route::get('/calls/contacts', [CallController::class, 'dialContacts'])->name('calls.contacts');
    });
    Route::middleware('permission:conversations.call')->group(function () {
        Route::post('/contacts/{contact}/call', [ContactController::class, 'startCall'])
            ->name('contacts.startCall');
    });

    // ─── Tenants (other SaaS platforms' tenants) ────────────────────────────
    // Whole module gated on tenants.view; managing platforms needs tenants.manage, re-checked inside the Livewire actions.
    Route::middleware('permission:tenants.view')->group(function () {
        Route::get('/tenants', [TenantController::class, 'index'])->name('tenants.index');
        Route::get('/tenants/platforms', [TenantController::class, 'platforms'])->name('tenants.platforms');
    });

    // ─── Meetings & calendar ────────────────────────────────────────────────
    // The page is a Livewire component that re-checks permissions on every action.
    Route::middleware('permission:meetings.view')->group(function () {
        Route::get('/meetings', [MeetingController::class, 'index'])->name('meetings.index');
        Route::get('/meetings/{meeting}/ics', [MeetingController::class, 'ics'])->whereNumber('meeting')->name('meetings.ics');

        // Google Calendar: each person connects their own account (the OAuth client is set in Settings).
        Route::get('/integrations/google/connect', [GoogleCalendarController::class, 'connect'])->name('google.connect');
        Route::get('/integrations/google/callback', [GoogleCalendarController::class, 'callback'])->name('google.callback');
        Route::post('/integrations/google/test', [GoogleCalendarController::class, 'test'])->middleware('throttle:10,1')->name('google.test');
        Route::post('/integrations/google/sync', [GoogleCalendarController::class, 'sync'])->middleware('throttle:6,1')->name('google.sync');
        Route::post('/integrations/google/disconnect', [GoogleCalendarController::class, 'disconnect'])->name('google.disconnect');
    });

    // ─── Task Management (Trello-style board) ──────────────────────────────
    // Whole feature gated on tasks.view. Livewire re-checks permissions on
    // every action (Livewire updates bypass route middleware).
    //
    // Ordering matters: the static /boards/create segment is registered BEFORE
    // the {board} wildcard, otherwise Laravel matches /boards/create to
    // {board}="create" and 404s. Same rule the campaigns/contacts/template
    // groups above already document.
    Route::middleware('permission:tasks.create')->group(function () {
        Route::get('/boards/create', [BoardController::class, 'create'])->name('boards.create');
        Route::post('/boards', [BoardController::class, 'store'])->name('boards.store');
        // Duplicate is a create in spirit: it stands up a new board. It reads an
        // existing board's structure but writes only a fresh, empty one — never
        // the source's cards. See BoardController::duplicate.
        Route::post('/boards/{board}/duplicate', [BoardController::class, 'duplicate'])->name('boards.duplicate');
    });
    Route::middleware('permission:tasks.view')->group(function () {
        Route::get('/boards', [BoardController::class, 'index'])->name('boards.index');
        // Convenience route: the default/only board renders the kanban board.
        Route::get('/tasks', [BoardController::class, 'showDefault'])->name('tasks.index');
        // Everything assigned to ME, across boards. Static segment, so it cannot be
        // shadowed by a wildcard.
        Route::get('/tasks/mine', [MyTasksController::class, 'index'])->name('tasks.mine');
        Route::get('/boards/{board}', [BoardController::class, 'show'])->name('boards.show');
    });
    Route::middleware('permission:tasks.edit')->group(function () {
        Route::get('/boards/{board}/edit', [BoardController::class, 'edit'])->name('boards.edit');
        Route::put('/boards/{board}', [BoardController::class, 'update'])->name('boards.update');
    });
    // Board reporting. Its own permission, not tasks.view: the page answers
    // "who is carrying what" and "how long does work sit here", which is a
    // manager's view of the team rather than the board itself. An agent who can
    // work cards does not need it. See RolesAndPermissionsSeeder.
    Route::middleware('permission:tasks.report')->group(function () {
        Route::get('/boards/{board}/report', [BoardReportController::class, 'show'])->name('boards.report');
        Route::get('/boards/{board}/report/export', [BoardReportController::class, 'export'])->name('boards.report.export');
        // Team-wide: every person's cards by status across all boards.
        Route::get('/tasks/report', [TeamTaskReportController::class, 'show'])->name('tasks.report');
        Route::get('/tasks/report/export', [TeamTaskReportController::class, 'export'])->name('tasks.report.export');
    });
    Route::middleware('permission:tasks.delete')->group(function () {
        // Archiving and deleting both take tasks.delete: archiving hides shared
        // work from everyone at once, which is the same blast radius as removing
        // it — the only difference is that it can be undone. See BoardController.
        Route::delete('/boards/{board}', [BoardController::class, 'destroy'])->name('boards.destroy');
        Route::post('/boards/{board}/archive', [BoardController::class, 'archive'])->name('boards.archive');
        Route::post('/boards/{board}/unarchive', [BoardController::class, 'unarchive'])->name('boards.unarchive');
    });

    // Board columns (statuses) are runtime-editable. Static paths only, so no
    // wildcard-shadowing concern, and gated on the admin-level
    // tasks.status.manage rather than tasks.edit — an agent may work cards
    // without being able to redefine which stages exist.
    Route::middleware('permission:tasks.status.manage')
        ->prefix('task-statuses')
        ->name('task-statuses.')
        ->group(function (): void {
            Route::get('/', [TaskStatusController::class, 'index'])->name('index');
            Route::post('/', [TaskStatusController::class, 'store'])->name('store');
            Route::put('/{taskStatus}', [TaskStatusController::class, 'update'])->name('update');
            Route::delete('/{taskStatus}', [TaskStatusController::class, 'destroy'])->name('destroy');
        });

    // ─── Settings ──────────────────────────────────────────────────────────
    Route::middleware('permission:settings.view')->group(function () {
        Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
    });
    Route::middleware('permission:settings.edit')->group(function () {
        Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
        Route::post('/settings/test-email', [SettingsController::class, 'sendTestEmail'])->name('settings.test-email');
        Route::post('/settings/test-voice', [SettingsController::class, 'testVoiceConnection'])->name('settings.test-voice');
        Route::post('/settings/test-ai', [SettingsController::class, 'testAiConnection'])->name('settings.test-ai');
        Route::get('/settings/ai/openrouter-models', [SettingsController::class, 'openRouterModels'])->name('settings.openrouter-models');
    });

    // ─── AI Lead CRM: platform keys, kill switch ────────────────────────────
    // `kill-switch` is registered before the {source} wildcard (and the wildcard is
    // constrained to [a-z0-9_]+, which excludes the hyphen) so it cannot be shadowed.
    Route::middleware('permission:leads.manage')->group(function () {
        Route::get('/lead-sources', [LeadSourceSettingsController::class, 'index'])->name('lead-sources.index');
        Route::post('/lead-sources/kill-switch', [LeadSourceSettingsController::class, 'killSwitch'])->name('lead-sources.kill-switch');
        Route::post('/lead-sources/autonomy', [LeadSourceSettingsController::class, 'autonomy'])->name('lead-sources.autonomy');
        Route::put('/lead-sources/{source}', [LeadSourceSettingsController::class, 'update'])
            ->where('source', '[a-z0-9_]+')->name('lead-sources.update');
        Route::post('/lead-sources/{source}/test', [LeadSourceSettingsController::class, 'test'])
            ->where('source', '[a-z0-9_]+')->middleware('throttle:6,1,lead-source-test:')->name('lead-sources.test');

        // Static segments (/create) before the {leadProfile} wildcards.
        Route::get('/lead-profiles', [LeadProfileController::class, 'index'])->name('lead-profiles.index');
        Route::get('/lead-profiles/create', [LeadProfileController::class, 'create'])->name('lead-profiles.create');
        Route::post('/lead-profiles', [LeadProfileController::class, 'store'])->middleware('throttle:6,1,lead-store:')->name('lead-profiles.store');
        Route::get('/lead-profiles/{leadProfile}/edit', [LeadProfileController::class, 'edit'])->name('lead-profiles.edit');
        Route::put('/lead-profiles/{leadProfile}', [LeadProfileController::class, 'update'])->middleware('throttle:12,1,lead-update:')->name('lead-profiles.update');
        Route::post('/lead-profiles/{leadProfile}/rebuild-query', [LeadProfileController::class, 'rebuildQuery'])->middleware('throttle:6,1,lead-rebuild:')->name('lead-profiles.rebuild-query');
        Route::post('/lead-profiles/{leadProfile}/pull', [LeadProfileController::class, 'pullNow'])->middleware('throttle:6,1,lead-pull:')->name('lead-profiles.pull');
        Route::post('/lead-profiles/{leadProfile}/qualify', [LeadProfileController::class, 'qualifyNow'])
            ->middleware('throttle:6,1,lead-qualify:')->name('lead-profiles.qualify');
        Route::post('/lead-profiles/{leadProfile}/reset-pull', [LeadProfileController::class, 'resetPull'])->name('lead-profiles.reset-pull');
        Route::delete('/lead-profiles/{leadProfile}', [LeadProfileController::class, 'destroy'])->name('lead-profiles.destroy');

        // Drafts waiting for a person, replies that need one, and the sidebar badge counts.
        Route::get('/lead-approvals', [\App\Http\Controllers\LeadApprovalController::class, 'index'])->name('lead-approvals.index');
        Route::get('/lead-approvals/attention', [\App\Http\Controllers\LeadApprovalController::class, 'attention'])->name('lead-approvals.attention');
        Route::post('/lead-approvals/messages/{message}/approve', [\App\Http\Controllers\LeadApprovalController::class, 'approve'])
            ->middleware('throttle:30,1,lead-approve:')->name('lead-approvals.approve');
        Route::post('/lead-approvals/messages/{message}/discard', [\App\Http\Controllers\LeadApprovalController::class, 'discard'])->name('lead-approvals.discard');
        Route::post('/lead-approvals/replies/{reply}/resolve', [\App\Http\Controllers\LeadApprovalController::class, 'resolveReply'])->name('lead-approvals.resolve');
    });

    Route::middleware('permission:leads.view')->group(function () {
        Route::get('/leads', [LeadController::class, 'index'])->name('leads.index');
        Route::get('/leads/{lead}', [LeadController::class, 'show'])->name('leads.show');
    });

    // ─── User Management ───────────────────────────────────────────────────
    Route::middleware('permission:users.create')->group(function () {
        Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
    });
    Route::middleware('permission:users.view')->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
    });

    // Managers decide which people only see records they created.
    Route::middleware('permission:users.scope')->group(function () {
        Route::get('/team-access', [\App\Http\Controllers\TeamAccessController::class, 'index'])->name('team-access.index');
        Route::patch('/team-access/{user}', [\App\Http\Controllers\TeamAccessController::class, 'update'])->name('team-access.update');
    });

    // Team-load dashboard (Phase 15) — separate permission from users.*
    // so managers get team visibility without user-CRUD rights.
    // See RolesAndPermissionsSeeder for the team.view → role grants.
    Route::middleware('permission:team.view')->group(function () {
        Route::get('/team', [TeamLoadController::class, 'index'])
            ->name('team.index');
        // Live operations wallboard — realtime call board (Livewire Wallboard).
        Route::view('/wallboard', 'wallboard.index')->name('wallboard');
        // Who is signed in right now; ending sessions is further gated by users.edit
        // inside the Livewire component.
        Route::view('/user-monitor', 'user-monitor.index')->name('user-monitor');
    });
    Route::middleware('permission:users.edit')->group(function () {
        Route::get('/users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::post('/users/{user}/toggle-active', [UserController::class, 'toggleActive'])->name('users.toggleActive');
    });
    Route::middleware('permission:users.delete')->group(function () {
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
    });
});

require __DIR__.'/auth.php';
