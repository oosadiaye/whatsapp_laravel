# Tenants module — design

Approved by the user 2026-12-01 (approach + feed format, then screens/messaging/sync). Status: awaiting the user's review of this written spec.

## Goal
One place in BlastIQ that lists every **tenant** of the user's other SaaS platforms (estate management, the Quot apps, later others),
lets staff **message** them through the existing campaign tools, and keeps tenant owners **synced into Contacts and Groups**.

## Decisions taken
| Question | Decision |
|---|---|
| Purpose | Directory + messaging + Contacts sync, built in stages |
| How data arrives | Each platform exposes a small standard, read-only, token-protected HTTP API; BlastIQ **pulls** it. (No direct database reads. Push/webhooks are a possible later addition, never a replacement for the pull.) |
| First platforms | Estate management (Laravel) and the Quot apps (VMS/HR/School/Scan — mixed stacks) |
| Who sees it | `admin` and `manager` (new permissions `tenants.view`, `tenants.manage`); not `user` or `agent` |

## Architecture
```
Platform (any stack)  --HTTPS, Bearer token-->  GET /api/blastiq/v1/ping , /tenants
                                                  |
BlastIQ: platforms (registry) -> PlatformFeedClient -> TenantSyncService -> platform_tenants (mirror)
                                                                              |-> Tenants screens
                                                                              |-> ContactSync -> Contacts + Groups -> existing Campaigns
```
The mirror means the module keeps working when a platform is down.

## The feed contract (v1) — what a platform must serve
All calls: HTTPS, `Authorization: Bearer <token>`, `Accept: application/json`.

`GET {base}/api/blastiq/v1/ping` -> `{ "platform": "Estate Manager", "version": "1", "tenant_count": 42 }`

`GET {base}/api/blastiq/v1/tenants?limit=200&cursor=<opaque>&updated_since=<ISO-8601>`
-> `{ "data": [ Tenant, ... ], "next_cursor": "<opaque>" | null }`

Tenant:
| Field | Required | Notes |
|---|---|---|
| `id` | yes | string/int, unique within the platform |
| `name` | yes | max 190 |
| `status` | yes | `active`, `trial`, `suspended`, `cancelled`, `pending`; anything else is stored as `unknown` |
| `plan` | no | max 120 |
| `slug`, `domain` | no | |
| `url` | no | https link used for "Open in platform" |
| `owner` | no | `{ "name", "email", "phone" }`; the person BlastIQ messages |
| `created_at`, `trial_ends_at`, `last_active_at` | no | ISO-8601 |
| `users_count` | no | integer |
| `extra` | no | object of platform-specific facts (stored as JSON, shown in the side panel) |

Limits enforced by BlastIQ: max 500 items per page (it asks for 200), response body max 2 MB, 15 s timeout, redirects not followed,
max 200 pages per pass. Strings are trimmed to their column length; a malformed item is skipped and counted, never fatal.

## Data model
`platforms`: id, user_id (who connected it; owns the synced Contacts), name, slug (unique), base_url, token (encrypted cast, hidden),
is_active, sync_interval_minutes (5/15/30/60, default 15), sync_contacts (bool, default false), last_sync_started_at, last_synced_at,
last_full_sync_at, sync_cursor (watermark), last_error (300), tenant_count, platform_version, timestamps.

`platform_tenants`: id, platform_id (FK cascade), external_id, name, slug, domain, url, status, plan, owner_name, owner_email, owner_phone,
remote_created_at, trial_ends_at, last_active_at, users_count, extra (json), synced_at, removed_remote_at (null), contact_id (FK, null on delete),
timestamps. Unique (platform_id, external_id). Indexes (platform_id, status) and (status, trial_ends_at).

## Sync
- `platforms:sync` ticks every minute; it queues **one job per due platform** (`SyncPlatformJob`, 10-minute timeout) so a slow platform never delays the others; `--now` runs inline for diagnosis. "Sync now" on the screen queues the same job (never runs in the web request).
- Normal pass: tenants changed since the stored watermark; the watermark moves only after the whole pass succeeded.
- Nightly full pass (`platforms:sync --full`, 03:30): fetches everything; tenants not returned get `removed_remote_at` (history kept).
  **Safeguard (from review):** a full pass that returns nothing, or would remove more than half of the known tenants (and more than 20), is refused with a plain error and marks nothing; an administrator confirms with `--accept-removals`. Ids are compared case-insensitively, and a tenant the platform sent malformed (but with an id) counts as still present.
- Per-platform `Cache::lock('platform-sync:{id}')`; one platform failing never stops another; the last good mirror stays visible.
- Failures become plain-language `last_error`: token rejected (401/403), cannot reach address / DNS, timed out, reply is not in the standard
  format (names the missing field), too large, rate limited (429), server error (5xx). Raw response bodies are never shown (logged only).
- "Test connection" = `ping` + the first page, reporting conformance (counts of valid/skipped items and the first missing required field).

## Safety
- Token encrypted at rest, hidden from serialisation, never logged or rendered; the form shows "saved — leave blank to keep".
- Changing a platform's address to a different scheme/host/port requires entering the token again, clears the old mirror and watermark; names and addresses must be unique;
  `platforms.user_id` is nulled (not cascaded) if the connecting user is deleted, and the next person to edit the platform takes it over.
- `base_url` must be `https://` (plain `http://localhost` / `127.0.0.1` allowed only when the app environment is local/testing).
  The host is resolved and refused if any address is private, loopback, link-local or reserved (stops the feature being used to probe the internal
  network); the check is repeated before every sync run, and redirects are disabled.
- Strict validation and length limits on every incoming field; unknown keys are ignored.
- Permissions: `tenants.view` (see list/panel, run "Message these"), `tenants.manage` (add/edit/disconnect platforms, Sync now, toggle contact sync).
  Both are in the admin/manager sets and excluded from `user` and `agent`. Livewire actions re-check on every call.
- Audit log entries (existing AuditService) for platform created/updated/deleted/token changed.
- Tenant owner details are business contact data: shown only to people holding `tenants.view`.

## Screens
- **Sidebar section "Tenants"** (admin/manager): "All tenants" and "Platforms".
- **All tenants** (`/tenants`): per-platform count strip; filters (platform, status, plan, "trial ends within N days", "inactive for N days", search name/domain/owner);
  rows with status chip, plan, owner, last active; row opens a side panel (profile, owner, `extra`, last synced, "Open in platform").
  Selection or "whole filter" -> **Message these (n)**.
- **Platforms** (`/tenants/platforms`): add/edit (name, address, token), Test connection, Sync now, interval, "Sync owners into Contacts", last sync/error, Disconnect.
- Accessible, keyboard-operable, responsive at phone width, themed with the existing Signal Desk tokens (light and dark).

## Messaging (stage 2)
"Message these" asks WhatsApp or Email, upserts the selected tenants' owners as Contacts (same upsert as Contacts sync), creates or refreshes a ContactGroup
named `Tenants · {Platform} · {filter label}` for the current user, and opens the **existing new-campaign page** with that group preselected. Nothing is sent
until the person reviews and sends; unsubscribe/suppression handling is the existing engine's. Owners with neither phone nor email are skipped and reported.

## Contacts sync (stage 3, opt-in per platform)
- Owner -> Contact: phone normalised with the existing import normaliser, email lower-cased, name set only when the Contact has none; `custom_fields.blastiq_tenants`
  records platform/tenant/plan/status per tenant (merged, never wiping other custom fields). Match by phone, then email. A Contact somebody **deleted** is not brought
  back by the automatic sync (only an explicit "Message these" may revive it); an unsubscribed/inactive Contact is never reactivated.
- Contact owner = the platform's `user_id`, so the existing per-owner visibility rules apply.
- Groups maintained automatically: `{Platform} · all` and `{Platform} · {status}`, tracked by `contact_groups.managed_platform_id` + `managed_key` (never by name), so the sync
  only rewrites groups it created, follows a platform rename, and two platforms cannot share a group; a status change moves the owner between status groups;
  cancelled or removed tenants move to `{Platform} · cancelled` — never deleted. Membership is applied as batched differences. Contacts are synced only when a pass changed something, on full passes, and the first time.
- Tenants with no phone and no email are skipped and counted in the sync summary.

## Delivery stages
1. **Directory:** migrations, models, feed client, sync service + command/schedule, permissions, Platforms and Tenants screens, Test connection, docs/PLATFORM-FEED.md
   with a Laravel snippet (Estate) and a Node/Express snippet (Quot apps).
2. **Messaging:** "Message these" hand-off to the existing campaign pages.
3. **Contacts sync:** opt-in per platform, with groups.
(Optional later: platforms push change notifications; per-tenant message history.)

## Testing
Contract tests with `Http::fake` (valid, invalid, oversized, paged, deletions, watermark behaviour); address-safety tests (private/loopback/redirect/http);
permission and Livewire tests; Contacts/group sync incl. soft-deleted Contacts and status moves; browser check of list, filters, side panel and the messaging
hand-off; full suite green.

## Out of scope (for now)
Writing back to platforms; platform-side admin actions; per-tenant message timeline; push webhooks; billing/invoice data; direct database connectors.

## Platform-side work (separate repos)
BlastIQ cannot read a platform until that platform serves the feed. The kit in docs/PLATFORM-FEED.md is the deliverable; adding the endpoint to the estate
management repo (and any Quot app) is a separate, per-repo change done after this module exists, and only on the user's go-ahead.
