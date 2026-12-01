<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreCampaignRequest;
use App\Models\Campaign;
use App\Models\ContactGroup;
use App\Models\MessageTemplate;
use App\Models\WhatsAppInstance;
use App\Services\CampaignService;
use App\Support\Csv;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CampaignController extends Controller
{
    public function __construct(
        private readonly CampaignService $campaignService,
    ) {}

    public function index(): View
    {
        // Single-tenant — every user with campaigns.view sees every campaign.
        // user_id stays as audit metadata identifying the original creator.
        $campaigns = Campaign::latest()->paginate(20);

        return view('campaigns.index', ['campaigns' => $campaigns]);
    }

    public function create(Request $request): View
    {
        return view('campaigns.create', [
            // Shared: every group visible across the company.
            'groups' => ContactGroup::all(),
            // ?group=ID (e.g. from the Tenants list): pre-tick that group if the person may see it.
            'selectedGroupIds' => array_filter([ContactGroup::visibleIdOrNull($request->query('group'))]),
            // Single-instance app: one WhatsApp number, shown read-only. The
            // send-time number picker is gone — store() resolves the FK to the
            // primary instance.
            'instance' => WhatsAppInstance::primary(),
            // Only APPROVED remote templates are eligible for live campaign sends.
            // Local templates remain available to manually populate the message body.
            'templates' => MessageTemplate::query()
                ->whereIn('status', [MessageTemplate::STATUS_APPROVED, MessageTemplate::STATUS_LOCAL])
                ->orderBy('whatsapp_instance_id')
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function store(StoreCampaignRequest $request): RedirectResponse
    {
        // The form has TWO submit buttons whose 'status' field tells the
        // controller what the user wants to happen:
        //   - Save as Draft → status=DRAFT  (just persist; no send)
        //   - Save & Launch → status=QUEUED (persist AND fan out to workers)
        // The controller used to hardcode 'DRAFT' which made 'Save & Launch'
        // silently broken — campaigns saved but never queued.
        $requestedStatus = $request->validated('status') === 'QUEUED' ? 'QUEUED' : 'DRAFT';

        $data = [
            'user_id' => auth()->id(),
            'name' => $request->validated('name'),
            'message' => $request->validated('message'),
            // Single-instance app: no picker in the form, so fall back to the
            // one primary number when the request doesn't carry an instance_id.
            'instance_id' => $request->validated('instance_id') ?: WhatsAppInstance::primary()?->id,
            'message_template_id' => $request->validated('message_template_id'),
            'template_language' => $request->validated('template_language'),
            'header_media_url' => $this->storeHeaderMedia($request->file('header_media')),
            'rate_per_minute' => $request->validated('rate_per_minute', 10),
            'delay_min' => $request->validated('delay_min', 3),
            'delay_max' => $request->validated('delay_max', 10),
            'scheduled_at' => $request->validated('scheduled_at'),
            // Always start as DRAFT in the DB, then if the user chose Save &
            // Launch we route through the same pipeline as the show-page
            // Launch button (CampaignService::launch + reachability check).
            // This keeps a single launch path with consistent guards.
            'status' => 'DRAFT',
        ];

        $campaign = Campaign::create($data);
        $campaign->contactGroups()->attach($request->validated('groups'));

        if ($requestedStatus === 'QUEUED') {
            // Mirror the launch() endpoint's strict reachability check, then
            // hand off to the campaign service. If reachability fails, the
            // campaign stays as DRAFT and we redirect with the actionable
            // hint — the user can fix the issue and click Launch on the
            // show page without re-creating the campaign.
            if ($campaign->header_media_url) {
                try {
                    $response = Http::timeout(5)->head($campaign->header_media_url);
                    if ($response->failed()) {
                        return redirect()
                            ->route('campaigns.show', $campaign)
                            ->with('warning',
                                "Saved as draft. Could not launch — header media URL returned HTTP {$response->status()}. "
                                ."Most common cause: 'public/storage' symlink missing on the server. "
                                ."Fix: SSH and run 'php artisan storage:link', then click Launch on this page."
                            );
                    }
                } catch (\Throwable $e) {
                    Log::warning('Pre-launch probe threw on store — proceeding anyway', [
                        'campaign_id' => $campaign->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // "Schedule for Later": a future scheduled_at defers the send.
            // Mark it QUEUED but do NOT dispatch now — the
            // campaigns:dispatch-scheduled cron launches it once the time
            // passes. Previously this path always launched immediately, so the
            // scheduler was dead code and "Schedule for Later" sent right away.
            if ($campaign->scheduled_at !== null && $campaign->scheduled_at->isFuture()) {
                $this->campaignService->schedule($campaign);

                return redirect()
                    ->route('campaigns.show', $campaign)
                    ->with('success', 'Campaign scheduled for '.$campaign->scheduled_at->format('M j, Y g:i A').'.');
            }

            $this->campaignService->launch($campaign);

            return redirect()
                ->route('campaigns.show', $campaign)
                ->with('success', 'Campaign created and launched.');
        }

        return redirect()
            ->route('campaigns.show', $campaign)
            ->with('success', 'Campaign saved as draft.');
    }

    /**
     * Persist an uploaded header-media file on the public disk and return an
     * absolute URL Meta can fetch. Returns null when no file was uploaded —
     * caller is responsible for falling back to the campaign's existing URL
     * (UPDATE flow) or omitting the header parameter (TEXT-header templates).
     */
    private function storeHeaderMedia(?UploadedFile $file): ?string
    {
        if ($file === null) {
            return null;
        }

        // Stored under storage/app/public/campaign-headers/{hash.ext}
        // and exposed via /storage/campaign-headers/... thanks to artisan storage:link.
        $path = $file->store('campaign-headers', 'public');

        // The 'public' disk has 'throw' => false (config/filesystems.php), so
        // permission/IO failures return false instead of throwing. Surface that
        // explicitly with a helpful exception — silently returning null would
        // create a campaign without the required header URL, then Meta would
        // reject every send with error 132012 in the queue worker.
        if ($path === false) {
            Log::error('Failed to store campaign header media', [
                'original_name' => $file->getClientOriginalName(),
                'mime' => $file->getClientMimeType(),
                'size' => $file->getSize(),
                'storage_root' => storage_path('app/public/campaign-headers'),
                'hint' => 'Check directory exists and is writable by the web user. Run: chmod -R 775 storage && chown -R www-data:www-data storage',
            ]);
            throw new \RuntimeException(
                'Could not save header media. The web server may lack write permission on storage/app/public/. '
                .'Run: chmod -R 775 storage && chown -R www-data:www-data storage'
            );
        }

        // Storage::url() returns a path-relative URL (e.g. "/storage/campaign-headers/abc.jpg").
        // Meta requires an absolute URL it can fetch publicly, so wrap with url().
        $absoluteUrl = url(Storage::disk('public')->url($path));

        // Best-effort reachability probe: log a WARNING if the URL doesn't
        // resolve from this server, but DON'T block the save. Save-time and
        // send-time have different reachability requirements:
        //  - Save-time: persisting a file. Should work even if outbound HTTP
        //    is firewalled, DNS doesn't resolve our own hostname internally,
        //    or the storage symlink is temporarily missing.
        //  - Send-time: Meta fetches the URL. THAT's where reachability is
        //    enforced (CampaignService::launch / CampaignBatchDispatch).
        // The previous strict-throw version 500'd on prod because the server
        // couldn't HEAD its own public hostname (split-horizon DNS); drafts
        // became un-savable until the symlink was fixed.
        if (! app()->runningUnitTests()) {
            $this->probeHeaderMediaReachable($absoluteUrl);
        }

        return $absoluteUrl;
    }

    /**
     * Soft probe: log a warning if the just-uploaded header URL isn't
     * reachable from this server. Never throws — saving a draft must
     * not depend on outbound HTTP. The strict check happens at launch.
     */
    private function probeHeaderMediaReachable(string $url): void
    {
        try {
            $response = Http::timeout(3)
                ->head($url);

            if ($response->failed()) {
                Log::warning('Header media URL probe failed (non-fatal)', [
                    'url' => $url,
                    'status' => $response->status(),
                    'note' => 'Save proceeded. Strict check will run at launch.',
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Header media URL probe threw (non-fatal)', [
                'url' => $url,
                'error' => $e->getMessage(),
                'note' => 'Could not probe (firewall / DNS / cert). Save proceeded.',
            ]);
        }
    }

    public function show(string $id): View
    {
        // Single-tenant — any campaigns.view user can open any campaign.
        $campaign = Campaign::with([
            'whatsAppInstance',
            // Eager-load each group with two counts: total contacts in that
            // group, and active contacts (the ones CampaignBatchDispatch
            // actually fans out to). The active count is what the user
            // really cares about because inactive contacts get filtered.
            'contactGroups' => fn ($q) => $q->withCount([
                'contacts as total_contacts_count',
                'contacts as active_contacts_count' => fn ($cq) => $cq->where('is_active', true),
            ]),
        ])
            ->findOrFail($id);

        return view('campaigns.show', ['campaign' => $campaign]);
    }

    /**
     * Editable statuses. RUNNING is excluded because workers are actively
     * reading the campaign config to send messages — mid-flight edits would
     * race with sends and could ship inconsistent state to half the recipients.
     * COMPLETED / FAILED / CANCELLED are terminal — use Clone to make a new
     * campaign instead of mutating one that's already done.
     */
    private const EDITABLE_STATUSES = ['DRAFT', 'QUEUED', 'PAUSED'];

    /**
     * Deletable statuses. Everything except RUNNING — RUNNING has live worker
     * jobs in the queue that read this campaign's config to dispatch sends;
     * deleting the row mid-flight orphans those jobs and they 500 when they
     * try to refresh the model. Pause first, THEN delete.
     */
    private const DELETABLE_STATUSES = ['DRAFT', 'QUEUED', 'PAUSED', 'COMPLETED', 'FAILED', 'CANCELLED'];

    public function edit(string $id): View
    {
        // Single-tenant: any campaigns.edit user can edit any campaign; the
        // route permission is the only gate.
        $campaign = Campaign::with('contactGroups')->findOrFail($id);

        // Defense in depth: views hide the Edit button for non-editable statuses,
        // but a direct URL navigation must also be rejected.
        abort_unless(
            in_array($campaign->status, self::EDITABLE_STATUSES, true),
            403,
            "Cannot edit a campaign with status \"{$campaign->status}\". Clone it to make a new editable copy.",
        );

        return view('campaigns.edit', [
            'campaign' => $campaign,
            // Shared: every group visible across the company.
            'groups' => ContactGroup::all(),
            // Single-instance app: one number, shown read-only (no picker).
            'instance' => WhatsAppInstance::primary(),
            'templates' => MessageTemplate::all(),
        ]);
    }

    public function update(StoreCampaignRequest $request, string $id): RedirectResponse
    {
        $campaign = Campaign::findOrFail($id);

        // Mirror the edit() guard — accept updates only for editable statuses.
        // A user could otherwise POST directly to this endpoint while bypassing
        // the edit form (curl, scripted, replayed-after-launch).
        abort_unless(
            in_array($campaign->status, self::EDITABLE_STATUSES, true),
            403,
            "Cannot update a campaign with status \"{$campaign->status}\".",
        );

        // Keep existing header URL if no new file was uploaded — users editing
        // unrelated fields (e.g. groups, schedule) shouldn't lose their image.
        $newHeaderUrl = $this->storeHeaderMedia($request->file('header_media'))
            ?? $campaign->header_media_url;

        $campaign->update([
            'name' => $request->validated('name'),
            'message' => $request->validated('message'),
            // Single-instance app: keep the campaign's existing number; only the
            // primary is available. Picker was removed from the edit form.
            'instance_id' => $campaign->instance_id ?: WhatsAppInstance::primary()?->id,
            'message_template_id' => $request->validated('message_template_id'),
            'template_language' => $request->validated('template_language'),
            'header_media_url' => $newHeaderUrl,
            'rate_per_minute' => $request->validated('rate_per_minute', 10),
            'delay_min' => $request->validated('delay_min', 3),
            'delay_max' => $request->validated('delay_max', 10),
            'scheduled_at' => $request->validated('scheduled_at'),
        ]);

        $campaign->contactGroups()->sync($request->validated('groups'));

        // Same Save-as-Draft vs Save-&-Launch dispatch as store(): if the
        // edit form's button posted status=QUEUED, run the campaign through
        // the launch pipeline. Without this, users editing a draft and
        // clicking the green button would see 'Campaign updated' but the
        // status stayed DRAFT — the exact bug user reported as
        // 'still remain in draft status' after edit + launch.
        if ($request->validated('status') === 'QUEUED' && $campaign->status === 'DRAFT') {
            // Defer to the scheduler when a future send time was set — mirrors
            // store(). Without this, "Save & Launch" on an edit carrying a future
            // scheduled_at fans out the whole audience immediately instead of at
            // the scheduled time (the exact bug store() already guards against).
            if ($campaign->scheduled_at !== null && $campaign->scheduled_at->isFuture()) {
                $this->campaignService->schedule($campaign);

                return redirect()
                    ->route('campaigns.show', $campaign)
                    ->with('success', 'Campaign updated and scheduled.');
            }

            if ($campaign->header_media_url) {
                try {
                    $response = Http::timeout(5)->head($campaign->header_media_url);
                    if ($response->failed()) {
                        return redirect()
                            ->route('campaigns.show', $campaign)
                            ->with('warning',
                                "Updated as draft. Could not launch — header media URL returned HTTP {$response->status()}. "
                                ."Most common cause: 'public/storage' symlink missing on the server. "
                                ."Fix: SSH and run 'php artisan storage:link', then click Launch on this page."
                            );
                    }
                } catch (\Throwable $e) {
                    Log::warning('Pre-launch probe threw on update — proceeding anyway', [
                        'campaign_id' => $campaign->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $this->campaignService->launch($campaign);

            return redirect()
                ->route('campaigns.show', $campaign)
                ->with('success', 'Campaign updated and launched.');
        }

        return redirect()
            ->route('campaigns.show', $campaign)
            ->with('success', 'Campaign updated successfully.');
    }

    public function destroy(string $id): RedirectResponse
    {
        $campaign = Campaign::findOrFail($id);

        // Block deletion of RUNNING campaigns — see DELETABLE_STATUSES doc.
        // The user must Pause or Cancel first, which both stop worker dispatch
        // before the delete is allowed.
        if (! in_array($campaign->status, self::DELETABLE_STATUSES, true)) {
            return redirect()
                ->route('campaigns.show', $campaign)
                ->with('error', "Cannot delete a {$campaign->status} campaign. Pause or Cancel it first.");
        }

        $campaign->delete();

        return redirect()
            ->route('campaigns.index')
            ->with('success', 'Campaign deleted successfully.');
    }

    /**
     * Bulk-delete campaigns selected on the index page.
     *
     * Pattern mirrors clearQueue() (bulk-cancel): scoped to the current user
     * via where('user_id', ...), validated as a list of UUIDs (campaign PK
     * shape), and silently skips RUNNING campaigns to match the single
     * destroy() guard. Returns to /campaigns with a counted flash so the
     * operator sees both "deleted X" and "skipped Y because running."
     */
    public function bulkDestroy(Request $request): RedirectResponse
    {
        // Accept either integer auto-increment IDs (the current
        // campaigns migration) or string UUIDs (in case the table shape
        // shifts later). The whereIn() below safely accepts a mixed array.
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['required'],
        ]);

        // Single-tenant — any campaigns.delete user can bulk-delete any
        // campaigns. The whereIn() pulls only the rows the user actually
        // listed, so other users' campaigns can't be deleted by accident.
        $campaigns = Campaign::whereIn('id', $validated['ids'])->get();

        $deleted = 0;
        $skipped = 0;
        foreach ($campaigns as $campaign) {
            if (! in_array($campaign->status, self::DELETABLE_STATUSES, true)) {
                $skipped++;

                continue;
            }
            $campaign->delete();
            $deleted++;
        }

        // Single combined flash so the operator sees the whole outcome
        // in one toast, not two separate ones.
        $message = "Deleted {$deleted} campaign".($deleted === 1 ? '' : 's').'.';
        if ($skipped > 0) {
            $message .= " Skipped {$skipped} running campaign".($skipped === 1 ? '' : 's').' — pause or cancel first.';
        }

        return redirect()
            ->route('campaigns.index')
            ->with($skipped > 0 && $deleted === 0 ? 'error' : 'success', $message);
    }

    public function launch(string $id): RedirectResponse
    {
        $campaign = Campaign::findOrFail($id);

        // Only a DRAFT or (scheduled) QUEUED campaign may be launched. Without
        // this guard a replayed/double-submitted POST — or a "launch" on a
        // RUNNING/PAUSED/CANCELLED/COMPLETED campaign — dispatches a second
        // CampaignBatchDispatch (a double-send), or relaunches a CANCELLED
        // campaign and wedges it in RUNNING forever. edit/update/destroy already
        // guard their statuses; launch() was the gap.
        abort_unless(
            in_array($campaign->status, ['DRAFT', 'QUEUED'], true),
            403,
            'This campaign cannot be launched from its current status.',
        );

        // Reachability probe at launch — but warn-and-proceed rather than
        // hard-block. Two reasons:
        //   1. The app server's view of its own public URL doesn't always
        //      match Meta's view (split-horizon DNS, internal firewall).
        //      Meta's edge might fetch successfully even when our probe
        //      can't.
        //   2. Hard-blocking left users stuck in DRAFT with no way to launch
        //      — exactly what they reported. Better to launch and surface
        //      Meta's real error code on the message log if it actually
        //      fails, since that error message now includes the storage:link
        //      remediation hint.
        $warnMessage = null;
        if ($campaign->header_media_url && ! app()->runningUnitTests()) {
            try {
                $response = Http::timeout(5)
                    ->head($campaign->header_media_url);

                if ($response->failed()) {
                    Log::warning('Launch-time reachability probe says 404 — launching anyway', [
                        'campaign_id' => $campaign->id,
                        'url' => $campaign->header_media_url,
                        'status' => $response->status(),
                    ]);
                    $warnMessage = "Heads-up: header media URL probed as HTTP {$response->status()} from the server. "
                        .'Launch proceeded — Meta may still reach it externally. '
                        ."If sends fail with 131053, run 'php artisan storage:link' on the server.";
                }
            } catch (\Throwable $e) {
                Log::warning('Pre-launch probe threw — launching anyway', [
                    'campaign_id' => $campaign->id,
                    'url' => $campaign->header_media_url,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->campaignService->launch($campaign);

        $flash = $warnMessage
            ? ['warning' => $warnMessage]
            : ['success' => 'Campaign launched successfully.'];

        return redirect()
            ->route('campaigns.show', $campaign)
            ->with($flash);
    }

    public function pause(string $id): RedirectResponse
    {
        $campaign = Campaign::findOrFail($id);

        // Only a RUNNING campaign can be paused (mirrors EmailCampaignController).
        // Without this guard, pausing a QUEUED campaign before its
        // CampaignBatchDispatch job runs makes the job's atomic
        // where('status','QUEUED') claim fail — the audience is NEVER fanned out —
        // and a subsequent resume() would flip it to RUNNING with 0 contacts
        // dispatched, leaving it stuck RUNNING forever.
        abort_unless(
            $campaign->status === 'RUNNING',
            403,
            "Cannot pause a campaign with status \"{$campaign->status}\".",
        );

        $this->campaignService->pause($campaign);

        return redirect()->back()->with('success', 'Campaign paused.');
    }

    public function resume(string $id): RedirectResponse
    {
        $campaign = Campaign::findOrFail($id);

        // Only a PAUSED campaign can be resumed. resume() flips status straight to
        // RUNNING without re-dispatching a batch, so resuming anything else (e.g. a
        // QUEUED/DRAFT campaign) would strand it in RUNNING with nothing sending.
        abort_unless(
            $campaign->status === 'PAUSED',
            403,
            "Cannot resume a campaign with status \"{$campaign->status}\".",
        );

        $this->campaignService->resume($campaign);

        return redirect()->back()->with('success', 'Campaign resumed.');
    }

    public function cancel(string $id): RedirectResponse
    {
        $campaign = Campaign::findOrFail($id);
        $cancelledLogs = $this->campaignService->cancel($campaign);

        $message = $cancelledLogs > 0
            ? "Campaign cancelled. {$cancelledLogs} pending sends aborted."
            : 'Campaign cancelled.';

        return redirect()->back()->with('success', $message);
    }

    /**
     * Bulk-cancel every QUEUED or RUNNING campaign owned by the current user.
     * Useful as a "panic button" when the queue worker has been down and a
     * backlog has accumulated. Each campaign goes through the same cancel()
     * service flow (status → CANCELLED, pending logs aborted, queue jobs
     * best-effort cleaned up) so the cleanup is consistent.
     */
    public function clearQueue(): RedirectResponse
    {
        // Single-tenant: clear-queue is account-wide. The user clicking it
        // must have campaigns.cancel; that's the gate. Anyone in the company
        // hitting the panic button cancels every stuck campaign so the
        // queue worker can recover.
        $stuck = Campaign::whereIn('status', ['QUEUED', 'RUNNING'])->get();

        $totalLogs = 0;
        foreach ($stuck as $campaign) {
            $totalLogs += $this->campaignService->cancel($campaign);
        }

        $count = $stuck->count();
        $message = $count === 0
            ? 'No queued or running campaigns to clear.'
            : "Cleared {$count} campaign(s). {$totalLogs} pending sends aborted.";

        return redirect()->route('campaigns.index')->with('success', $message);
    }

    public function clone(string $id): RedirectResponse
    {
        $campaign = Campaign::findOrFail($id);
        $cloned = $this->campaignService->clone($campaign);

        return redirect()
            ->route('campaigns.edit', $cloned)
            ->with('success', 'Campaign cloned as draft.');
    }

    public function exportLogs(string $id): StreamedResponse
    {
        $campaign = Campaign::findOrFail($id);

        $filename = 'campaign_'.$campaign->id.'_logs_'.now()->format('Y-m-d').'.csv';

        // Stream the logs lazily (audit M5): lazy() chunks by id under the hood
        // and eager-loads `contact` per chunk, so a large campaign's logs are
        // never all materialised in memory before the download begins.
        return response()->streamDownload(function () use ($campaign) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['phone', 'contact_name', 'status', 'sent_at', 'delivered_at', 'read_at', 'error_message']);

            foreach ($campaign->messageLogs()->with('contact')->lazy() as $log) {
                fputcsv($handle, [
                    Csv::safe($log->phone),
                    Csv::safe($log->contact?->name ?? ''),
                    $log->status,
                    $log->sent_at?->toDateTimeString(),
                    $log->delivered_at?->toDateTimeString(),
                    $log->read_at?->toDateTimeString(),
                    Csv::safe($log->error_message),
                ]);
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv']);
    }
}
