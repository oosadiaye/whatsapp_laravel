<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreEmailCampaignRequest;
use App\Models\ContactGroup;
use App\Models\EmailCampaign;
use App\Models\EmailTemplate;
use App\Services\EmailCampaignService;
use App\Support\EmailTemplateLibrary;
use App\Support\MailConfig;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Bulk email campaigns to contacts (prospects). Single-tenant: every permitted
 * user sees every campaign; the route permissions (email.*) are the gate.
 */
class EmailCampaignController extends Controller
{
    public function __construct(private readonly EmailCampaignService $service) {}

    /** Statuses a campaign can be filtered by (the full lifecycle). */
    public const FILTER_STATUSES = [
        EmailCampaign::STATUS_DRAFT, EmailCampaign::STATUS_SCHEDULED, EmailCampaign::STATUS_QUEUED,
        EmailCampaign::STATUS_SENDING, EmailCampaign::STATUS_SENT, EmailCampaign::STATUS_PAUSED,
        EmailCampaign::STATUS_FAILED, EmailCampaign::STATUS_CANCELLED,
    ];

    /** Every campaign, newest first, narrowed by ?q= (name or subject), ?status= and ?from= / ?to= (created date). */
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'in:'.implode(',', self::FILTER_STATUSES)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $campaigns = EmailCampaign::query()
            ->when(filled($filters['q'] ?? null), function ($query) use ($filters): void {
                // The person's % and _ are literal; '!' is an explicit escape so MySQL and SQLite agree.
                $like = '%'.preg_replace('/([!%_])/', '!$1', trim($filters['q'])).'%';
                $query->where(fn ($q) => $q->whereRaw("name LIKE ? ESCAPE '!'", [$like])->orWhereRaw("subject LIKE ? ESCAPE '!'", [$like]));
            })
            ->when(filled($filters['status'] ?? null), fn ($query) => $query->where('status', $filters['status']))
            ->when(filled($filters['from'] ?? null), fn ($query) => $query->where('created_at', '>=', $this->dayStart($filters['from'])))
            ->when(filled($filters['to'] ?? null), fn ($query) => $query->where('created_at', '<', $this->dayStart($filters['to'])->addDay()))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return view('email-campaigns.index', [
            'campaigns' => $campaigns,
            'statuses' => self::FILTER_STATUSES,
            'filters' => $filters,
            'hasFilters' => array_filter($filters, fn ($v) => filled($v)) !== [],
        ]);
    }

    /** Start of a calendar day in the business timezone, as a UTC moment (created_at is stored in UTC). */
    private function dayStart(string $date): \Illuminate\Support\Carbon
    {
        return \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $date, config('app.business_timezone'))->startOfDay()->utc();
    }

    public function create(Request $request): View
    {
        return view('email-campaigns.create', [
            'groups' => ContactGroup::all(),
            // ?group=ID (e.g. from the Tenants list): pre-tick that group if the person may see it.
            'selectedGroupIds' => array_filter([ContactGroup::visibleIdOrNull($request->query('group'))]),
            'templates' => EmailTemplateLibrary::all(),
            'savedTemplates' => EmailTemplate::latest()->get(['id', 'name', 'body_html']),
            'preselectHtml' => $this->preselectHtml(),
        ]);
    }

    /**
     * The body to pre-fill the composer with: a starter design (?template=key)
     * or one of the team's saved templates (?email_template=id).
     */
    private function preselectHtml(): string
    {
        $starter = EmailTemplateLibrary::html((string) request('template'));
        if ($starter !== '') {
            return $starter;
        }

        if (request()->filled('email_template')) {
            return (string) (EmailTemplate::find(request('email_template'))?->body_html ?? '');
        }

        return '';
    }

    public function store(StoreEmailCampaignRequest $request): RedirectResponse
    {
        $data = $request->validated();

        $campaign = EmailCampaign::create([
            'user_id' => auth()->id(),
            'name' => $data['name'],
            'subject' => $data['subject'],
            'from_name' => $data['from_name'] ?? null,
            'reply_to' => $data['reply_to'] ?? null,
            'body_html' => $data['body_html'],
            'rate_per_minute' => $data['rate_per_minute'] ?? 60,
            'recurrence' => $data['recurrence'] ?? EmailCampaign::RECURRENCE_NONE,
            'recurrence_until' => $data['recurrence_until'] ?? null,
            'status' => EmailCampaign::STATUS_DRAFT,
        ]);
        $campaign->contactGroups()->attach($data['groups']);

        return $this->applyAction($campaign, $data['action'] ?? 'draft', $data['scheduled_at'] ?? null);
    }

    public function show(string $id): View
    {
        $campaign = EmailCampaign::with('contactGroups')->findOrFail($id);

        return view('email-campaigns.show', [
            'campaign' => $campaign,
            'recipientCount' => $this->service->recipientCount($campaign),
        ]);
    }

    public function edit(string $id): View
    {
        $campaign = EmailCampaign::with('contactGroups')->findOrFail($id);

        abort_unless(
            in_array($campaign->status, EmailCampaign::EDITABLE_STATUSES, true),
            403,
            "Cannot edit a campaign that is {$campaign->status}.",
        );

        return view('email-campaigns.edit', [
            'campaign' => $campaign,
            'groups' => ContactGroup::all(),
            'templates' => EmailTemplateLibrary::all(),
            'savedTemplates' => EmailTemplate::latest()->get(['id', 'name', 'body_html']),
        ]);
    }

    public function update(StoreEmailCampaignRequest $request, string $id): RedirectResponse
    {
        $campaign = EmailCampaign::findOrFail($id);

        abort_unless(
            in_array($campaign->status, EmailCampaign::EDITABLE_STATUSES, true),
            403,
            "Cannot update a campaign that is {$campaign->status}.",
        );

        $data = $request->validated();
        $campaign->update([
            'name' => $data['name'],
            'subject' => $data['subject'],
            'from_name' => $data['from_name'] ?? null,
            'reply_to' => $data['reply_to'] ?? null,
            'body_html' => $data['body_html'],
            'rate_per_minute' => $data['rate_per_minute'] ?? 60,
            'recurrence' => $data['recurrence'] ?? EmailCampaign::RECURRENCE_NONE,
            'recurrence_until' => $data['recurrence_until'] ?? null,
        ]);
        $campaign->contactGroups()->sync($data['groups']);

        return $this->applyAction($campaign, $data['action'] ?? 'draft', $data['scheduled_at'] ?? null);
    }

    public function launch(string $id): RedirectResponse
    {
        $campaign = EmailCampaign::findOrFail($id);

        abort_unless(
            in_array($campaign->status, [EmailCampaign::STATUS_DRAFT, EmailCampaign::STATUS_SCHEDULED, EmailCampaign::STATUS_PAUSED], true),
            403,
            "Cannot send a campaign that is {$campaign->status}.",
        );

        $this->service->launch($campaign);

        return redirect()->route('email-campaigns.show', $campaign)
            ->with('success', 'Email campaign is sending.')
            ->with('warning', $this->mailTransportWarning());
    }

    public function pause(string $id): RedirectResponse
    {
        $campaign = EmailCampaign::findOrFail($id);

        abort_unless(
            $campaign->status === EmailCampaign::STATUS_SCHEDULED,
            403,
            'Only a scheduled campaign can be paused.',
        );

        $campaign->update(['status' => EmailCampaign::STATUS_PAUSED]);

        return redirect()->route('email-campaigns.show', $campaign)->with('success', 'Email campaign paused.');
    }

    public function resume(string $id): RedirectResponse
    {
        $campaign = EmailCampaign::findOrFail($id);

        abort_unless(
            $campaign->status === EmailCampaign::STATUS_PAUSED,
            403,
            'Only a paused campaign can be resumed.',
        );

        // Back to scheduled; the cron picks it up (immediately if the time has
        // already passed).
        $campaign->update(['status' => EmailCampaign::STATUS_SCHEDULED]);

        return redirect()->route('email-campaigns.show', $campaign)->with('success', 'Email campaign resumed.');
    }

    public function cancel(string $id): RedirectResponse
    {
        $campaign = EmailCampaign::findOrFail($id);
        $campaign->update(['status' => EmailCampaign::STATUS_CANCELLED]);

        return redirect()->route('email-campaigns.show', $campaign)->with('success', 'Email campaign cancelled.');
    }

    public function destroy(string $id): RedirectResponse
    {
        EmailCampaign::findOrFail($id)->delete();

        return redirect()->route('email-campaigns.index')->with('success', 'Email campaign deleted.');
    }

    /**
     * Resolve the create/update form's action button into a status transition.
     */
    private function applyAction(EmailCampaign $campaign, string $action, ?string $scheduledAt): RedirectResponse
    {
        if ($action === 'send') {
            $this->service->launch($campaign);

            return redirect()->route('email-campaigns.show', $campaign)
                ->with('success', 'Email campaign is sending.')
                ->with('warning', $this->mailTransportWarning());
        }

        if ($action === 'schedule' && $scheduledAt !== null) {
            $campaign->update(['status' => EmailCampaign::STATUS_SCHEDULED, 'scheduled_at' => $scheduledAt]);

            return redirect()->route('email-campaigns.show', $campaign)
                ->with('success', 'Email campaign scheduled for '.$campaign->scheduled_at->format('M j, Y g:i A').'.');
        }

        return redirect()->route('email-campaigns.show', $campaign)->with('success', 'Email campaign saved as draft.');
    }

    /**
     * A warning when the configured mail transport won't actually deliver mail
     * (audit M11): `log` writes to the log file and `array` discards, so a
     * campaign reports SENT while nothing arrives. Returns null for a real
     * transport (the warning flash is skipped when null).
     */
    private function mailTransportWarning(): ?string
    {
        // Reflect the transport the operator saved on the Settings page (DB), not
        // just the .env default, so the warning matches what a send will use.
        MailConfig::apply();
        $mailer = (string) config('mail.default');

        if (in_array($mailer, ['log', 'array', ''], true)) {
            return "Emails are NOT being delivered: the mail transport is \"{$mailer}\". "
                .'Configure SMTP under Settings → Email delivery for messages to actually send.';
        }

        if ($mailer === 'smtp' && blank(config('mail.mailers.smtp.host'))) {
            return 'Emails may not be delivered: the SMTP transport has no host configured. Set it under Settings → Email delivery.';
        }

        return null;
    }
}
