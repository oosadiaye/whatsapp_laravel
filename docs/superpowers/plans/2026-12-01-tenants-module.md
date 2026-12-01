# Tenants module — implementation plan

> For agentic workers: execute task by task, tests first (RED, then GREEN). Spec: `docs/superpowers/specs/2026-12-01-tenants-module-design.md`.
> Build order = the spec's three stages. Run `C:\xamppp\php\php.exe artisan test <path>` per task; full suite + `npm run test:js` + browser check at the end.

**Goal:** a "Tenants" module that pulls every tenant of the user's other SaaS platforms through a standard feed, shows them, lets staff message
them via existing campaigns, and syncs owners into Contacts/Groups.

**Architecture:** `platforms` registry -> `PlatformFeedClient` (HTTP, validation) -> `TenantSyncService` (upsert mirror) -> `platform_tenants`;
Livewire screens read the mirror; `TenantContactSync` upserts owners into Contacts + Groups; "Message these" feeds a ContactGroup to the existing campaign forms.

**Tech:** Laravel 12, Livewire 4, Laravel `Http` client (no SDK), existing `Setting`/`AuditService`/`ContactImportService::normalizePhone`.

## Reused code (verified in the repo)
- `App\Rules\SafeMailHost` IP/hostname logic (loopback/private/reserved, resolves in non-testing) -> extract the IP check into `App\Support\InternalAddress` and reuse.
- `AuditService::log(action, type, id, metadata)`; `ContactImportService::normalizePhone(raw, defaultCountryCode)`; `Contact::updateOrCreateIncludingTrashed` / `firstOrCreateIncludingTrashed`.
- Campaign create views read `old('groups', [])`; `ContactGroup::all()` is per-owner scoped.
- Mailbox-style due-by-interval command pattern (`mailbox:sync`), `Cache::lock` per connection (Google sync), error-explainer pattern (`MailErrorExplainer`).

---
## Stage 1 — Directory

### Task 1: schema, models, permissions
Files: Create `database/migrations/2026_12_02_000001_create_platforms_tables.php`, `app/Models/Platform.php`, `app/Models/PlatformTenant.php`,
`database/factories/PlatformFactory.php`, `PlatformTenantFactory.php`; Modify `database/seeders/RolesAndPermissionsSeeder.php`.
- Tables exactly as the spec's Data model (token `encrypted` cast + `$hidden`; `extra` json cast; unique (platform_id, external_id); indexes).
- `Platform`: `INTERVALS = [5,15,30,60]`, `isDue()`, `scopeDue()`, relation `tenants()`, `owner()` (user). `PlatformTenant`: STATUS constants, `scopeActiveRemote()` (removed_remote_at null), accessors `ownerLabel()`.
- Permissions `tenants.view`, `tenants.manage` in `$allPermissions`; excluded from `user` role array and absent from agent allowlist.
- Tests (`tests/Feature/Tenants/TenantModelsTest.php`): token encrypted at rest + hidden; unique per platform; due logic by interval; permissions per role (admin/manager yes; user/agent no).

### Task 2: address safety
Files: Create `app/Support/InternalAddress.php`, `app/Rules/SafePlatformUrl.php`; Modify `app/Rules/SafeMailHost.php` (delegate to the helper, behaviour unchanged).
- `SafePlatformUrl`: value must be `https://host[:port][/path]` (http allowed only for `localhost`/`127.0.0.1` when env is local/testing), no userinfo, host not an IP literal in a private/reserved range, hostname resolved (skipped in testing) and refused if any address is internal; max 255 chars.
- Tests (`tests/Unit/Tenants/SafePlatformUrlTest.php`): accepts public https; rejects http, `user:pw@`, 127.0.0.1/10.x/169.254.169.254/::1 literals, `ftp://`, empty, over-long; allows http://localhost only in testing. `SafeMailHost` existing tests stay green.

### Task 3: feed client + payload normaliser (pure, unit-tested)
Files: Create `app/Services/Tenants/PlatformFeedClient.php`, `app/Services/Tenants/TenantPayload.php`, `app/Services/Tenants/PlatformFeedException.php`.
- `TenantPayload::fromArray(array $raw): ?array` — requires `id`, `name`, `status`; trims/limits every field to its column size; status -> allowed set else `unknown`; dates parsed ISO-8601 (invalid -> null); `owner` object -> name/email(lower, FILTER_VALIDATE_EMAIL)/phone(max 32); `url` https only; `extra` object limited to 4 KB JSON; returns null for malformed items.
- `PlatformFeedClient::ping(Platform)` and `pages(Platform, ?string $updatedSince): \Generator`/`fetchAll` — `Http::withToken()->acceptJson()->timeout(15)->withoutRedirecting()`, header `User-Agent: BlastIQ-Tenant-Sync/1`, body size cap 2 MB, max 200 pages, page items cap 500, re-checks the host with `InternalAddress` before every run (DNS-rebinding mitigation), maps failures to `PlatformFeedException` with a plain-language message (401/403 token rejected; connect/DNS error; timeout; 429; 5xx; invalid JSON / missing `data` -> "not in the standard format"; oversize). Raw bodies never in messages.
- Tests: `tests/Unit/Tenants/TenantPayloadTest.php` (required fields, trimming, status mapping, bad email/phone/date/url, extra size, owner partial) and `tests/Feature/Tenants/PlatformFeedClientTest.php` with `Http::fake` (ping ok, paging via cursor, updated_since sent, each error mapping, redirect not followed, oversize, internal host refused, token sent only as Bearer).

### Task 4: sync service + command + schedule
Files: Create `app/Services/Tenants/TenantSyncService.php`, `app/Console/Commands/SyncPlatforms.php`; Modify `routes/console.php`.
- `TenantSyncService::sync(Platform, bool $full = false): array{created,updated,skipped,removed}` under `Cache::lock('platform-sync:{id}')` (busy -> exception "already running"). Normal pass sends `updated_since` = `sync_cursor`; upsert by (platform_id, external_id) in chunks; `synced_at=now()`; cursor advances only after the full pass succeeded; `full` pass marks not-returned tenants `removed_remote_at=now()` and clears it for returned ones; updates `tenant_count`, `platform_version`, `last_synced_at`, `last_error=null`; on failure stores the plain message in `last_error` and rethrows nothing to the command.
- `platforms:sync` command: due platforms only (`is_active`, interval), `--full` all active, `--platform=ID`; each in try/catch. Schedule: every minute (`withoutOverlapping`, `onOneServer`) and `platforms:sync --full` daily 03:30.
- Tests (`tests/Feature/Tenants/TenantSyncTest.php`): create/update/idempotent; skipped malformed counted; watermark only advances on success; failed pass keeps old mirror and sets `last_error`; full pass marks removed then restores; lock refuses a parallel run; command runs only due platforms, isolates failures, `--full`.

### Task 5: Platforms screen
Files: Create `app/Livewire/Tenants/Platforms.php`, `resources/views/livewire/tenants/platforms.blade.php`, `resources/views/tenants/platforms.blade.php`, `app/Http/Controllers/TenantController.php`; Modify `routes/web.php`, `resources/views/layouts/navigation.blade.php`.
- Routes under `permission:tenants.view` (`/tenants`, `/tenants/platforms`); Livewire actions re-check `tenants.manage` (`save`, `testConnection`, `syncNow`, `toggleContacts`, `disconnect`).
- Form: name, address (`SafePlatformUrl`), token (blank-keeps-existing), interval select, contacts-sync switch; token never rendered; Test connection shows ping + conformance (valid/skipped counts, first missing required field) and stores `platform_version`; Sync now (rate limit 6/min); Disconnect (confirm) deletes the platform and its mirror; Audit log on create/update/delete/token change; last sync / last error shown.
- Sidebar: "Tenants" section (`@can('tenants.view')`) with "All tenants" and "Platforms".
- Tests (`tests/Feature/Tenants/PlatformsScreenTest.php`): roles; save validates address/duplicates; token hidden in HTML and Livewire payload; blank token keeps; test connection success/failure messages; sync now; disconnect cascade; audit rows; non-managers get 403 on every action.

### Task 6: Tenants list + side panel
Files: Create `app/Livewire/Tenants/TenantList.php`, `resources/views/livewire/tenants/tenant-list.blade.php`, `resources/views/tenants/index.blade.php`.
- Per-platform count strip; filters (platform, status, plan, trial ends within N days, inactive for N days, search name/domain/owner) as URL-bound properties; paginated (25); sortable by name/last active/trial end; row opens panel (profile, owner, `extra` key/values escaped, last synced, "Open in platform" for https `url`). Removed-remote tenants hidden unless "show removed".
- Tests (`TenantListTest.php`): filters each work; search escapes `%`/`_`; panel shows data and hides nothing it should show; `extra` HTML escaped; `url` only rendered when https; permission gating; empty states.

### Task 7: platform integration kit (docs)
Files: Create `docs/PLATFORM-FEED.md`.
- Contract (verbatim from the spec), Laravel snippet (route group, controller reading Tenant model, token middleware using `hash_equals` on `BLASTIQ_FEED_TOKEN`, cursor pagination by `(updated_at,id)`), Node/Express snippet, curl examples, checklist, how to rotate a token.
- No code tests; the Laravel snippet is syntax-checked with `php -l` by pasting into a temp file.

## Stage 2 — Messaging

### Task 8: contact upsert service (shared by messaging and sync)
Files: Create `app/Services/Tenants/TenantContactSync.php`.
- `upsertOwner(PlatformTenant, User $owner): ?Contact` — phone via `ContactImportService::normalizePhone`, email lower-cased; match phone then email (`*IncludingTrashed`); name only when blank; merge `custom_fields['tenant']` = {platform, tenant, plan, status}; never reactivates an inactive Contact; links `contact_id`; returns null when no phone and no email.
- `groupFor(User, string $name): ContactGroup` — find or create by exact name for that user (restore if soft-deleted); `syncGroup(ContactGroup, Collection<Contact>)` sets membership and `contact_count`.
- Tests (`TenantContactSyncTest.php`): create/update/merge custom fields; matches existing by phone then email; soft-deleted Contact reused; inactive Contact stays inactive; no phone/email -> null; group created/refreshed idempotently; owner scoping.

### Task 9: "Message these"
Files: Modify `TenantList.php` + view (selection checkboxes, "whole filter" toggle, bar with WhatsApp/Email); Modify `CampaignController@create`, `EmailCampaignController@create` and the two create views.
- Action `messageSelected(string $channel)` (needs `tenants.view` and the channel's campaign-create permission): upsert owners, build group `Tenants · {Platform} · {filter label}` for the current user, then redirect to `campaigns.create` / `email-campaigns.create` with `?group={id}`; report skipped owners via flash.
- Campaign create: accept `group` query, validate it is a group the signed-in user can see, pre-tick it (`old('groups', $preselected)`); no change to sending.
- Tests (`TenantMessagingTest.php`): redirect target and group content for selection and whole-filter; skipped owners reported; permission checks both ways; create pages pre-tick only visible groups; foreign group id ignored.

## Stage 3 — Contacts sync

### Task 10: automatic Contacts + groups
Files: Modify `TenantSyncService.php` (call `TenantContactSync` after a successful pass when `platform.sync_contacts`), `TenantContactSync.php`.
- Per tenant: upsert owner as above (owner user = `platform.user_id`); maintain groups `{Platform} · all` and `{Platform} · {status}`; status change moves the owner; cancelled/removed tenants go to `{Platform} · cancelled`, never deleted; skipped count added to the sync summary; heavy passes chunked.
- Tests (`TenantContactsAutoSyncTest.php`): off by default; on creates contacts+groups; status move; cancel/removal move; no-contact tenants skipped; idempotent re-run; soft-deleted Contact reuse; sync summary shows contact counts.

### Task 11: wrap-up
- Docs: add a "Tenants" section to `docs/` (PLATFORM-FEED already) and a memory note.
- Full suite, `npm run test:js`, local browser check (Platforms add/test/sync against a faked local feed route, list, panel, messaging hand-off at desktop + 390px, dark mode), code-reviewer + security-reviewer pass on the feed client, address safety and permissions; fix findings; re-run suite.
- Not committed until the user says so.
