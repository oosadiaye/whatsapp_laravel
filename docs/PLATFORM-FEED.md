# Platform feed — integration kit (v1)

BlastIQ's **Tenants** module reads each of your SaaS platforms through one small, read-only, token-protected API. This page is everything a
platform needs to serve it. Once a platform serves the feed, add it in BlastIQ under **Tenants → Platforms → Connect a platform**, press
**Test connection**, then **Sync now**.

## The contract

All calls: **HTTPS**, header `Authorization: Bearer <token>`, `Accept: application/json`. Redirects are not followed by BlastIQ.

### `GET {base}/api/blastiq/v1/ping`
```json
{ "platform": "Estate Manager", "version": "1", "tenant_count": 42 }
```

### `GET {base}/api/blastiq/v1/tenants?limit=200&cursor=<opaque>&updated_since=<ISO-8601>`
```json
{
  "data": [
    {
      "id": "17",
      "name": "Palm Estate",
      "status": "active",
      "plan": "Standard",
      "slug": "palm-estate",
      "domain": "palm.example.com",
      "url": "https://palm.example.com/admin",
      "owner": { "name": "Ada Obi", "email": "ada@palm.test", "phone": "+2348012345678" },
      "created_at": "2026-01-02T03:04:05Z",
      "trial_ends_at": null,
      "last_active_at": "2026-11-30T09:15:00Z",
      "users_count": 12,
      "extra": { "units": 120 }
    }
  ],
  "next_cursor": "opaque-text-or-null"
}
```

| Field | Required | Notes |
|---|---|---|
| `id` | **yes** | string or integer, unique inside your platform, never reused |
| `name` | **yes** | up to 190 characters |
| `status` | **yes** | `active`, `trial`, `suspended`, `cancelled` or `pending` (anything else shows as "unknown") |
| `plan`, `slug`, `domain` | no | |
| `url` | no | `https://` link for "Open in platform" |
| `owner` | no | `{name, email, phone}`; the person BlastIQ messages. Phone with country code is best (`+234...`) |
| `created_at`, `trial_ends_at`, `last_active_at` | no | ISO-8601. If `last_active_at` is not sent, the "inactive for N days" filter simply cannot flag the tenant |
| `users_count` | no | whole number |
| `extra` | no | a flat-ish JSON object of facts you want visible (max 4 KB) |

Rules BlastIQ applies, so build to them:
- **Pagination:** return at most **500** items per page (BlastIQ asks for 200). `next_cursor` must be `null` on the last page and a **different** text on every other page.
- **Incremental sync:** when `updated_since` is sent, return tenants **changed at or after** that time (inclusive). Without it, return everything.
- **Deleted tenants:** simply stop returning them. BlastIQ's nightly full pass marks anything missing as *removed* (it keeps the history).
  **Safeguard:** if a full pass would remove more than half of the tenants BlastIQ knows about (and more than 20), or the feed comes back empty, BlastIQ refuses to mark them removed and shows an error, because that almost always means a problem on the platform. If the tenants really are gone, an administrator confirms with `php artisan platforms:sync --full --platform=ID --accept-removals`.
- A reply over **2 MB**, slower than **15 seconds**, a redirect, or a non-JSON reply is treated as an error and explained to the person in BlastIQ.
- Items missing `id`, `name` or `status` are skipped and counted (they do not stop the sync). A skipped item that still has an `id` is treated as *still there* (never as removed).
- Dates must be real ISO-8601 (`2026-12-01`, `2026-12-01T10:00:00Z`); words like `now` or `tomorrow` are ignored. Dates before 1970 or after 2100, and `users_count` above 100,000,000, are ignored.
- Keep ids stable and distinct ignoring upper/lower case (the database compares them that way).

## Laravel (Estate Manager and any other Laravel app)

1. Generate a token and keep it in the platform's `.env` (and paste the same value into BlastIQ):
   ```
   php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
   ```
   ```
   BLASTIQ_FEED_TOKEN=paste-the-64-character-value-here
   ```
2. `config/services.php`:
   ```php
   'blastiq_feed' => ['token' => env('BLASTIQ_FEED_TOKEN')],
   ```
3. Middleware `app/Http/Middleware/BlastiqFeedToken.php`:
   ```php
   <?php

   namespace App\Http\Middleware;

   use Closure;
   use Illuminate\Http\Request;
   use Symfony\Component\HttpFoundation\Response;

   class BlastiqFeedToken
   {
       public function handle(Request $request, Closure $next): Response
       {
           $expected = (string) config('services.blastiq_feed.token');

           // Constant-time comparison; an unset token means the feed is switched off, never "open".
           if ($expected === '' || ! hash_equals($expected, (string) $request->bearerToken())) {
               return response()->json(['message' => 'Unauthorized'], 401);
           }

           return $next($request);
       }
   }
   ```
4. Routes. If the app has `routes/api.php` (prefix `/api` is automatic) use this there; otherwise put it in `routes/web.php` with the full prefix shown in the comment.
   ```php
   use App\Http\Controllers\BlastiqFeedController;
   use App\Http\Middleware\BlastiqFeedToken;
   use Illuminate\Support\Facades\Route;

   // In routes/web.php use: Route::prefix('api/blastiq/v1') ...
   // BlastIQ reads up to 200 pages in a row on a full pass, so allow a generous rate for this one token.
   Route::prefix('blastiq/v1')->middleware(['throttle:600,1', BlastiqFeedToken::class])->group(function () {
       Route::get('ping', [BlastiqFeedController::class, 'ping']);
       Route::get('tenants', [BlastiqFeedController::class, 'tenants']);
   });
   ```
5. Controller `app/Http/Controllers/BlastiqFeedController.php` (written against Estate Manager's `Tenant` model: `name, slug, domain, email, status, trial_ends_at, plan()`, `adminUser()`;
   adapt the `present()` method for another app):
   ```php
   <?php

   namespace App\Http\Controllers;

   use App\Models\Tenant;
   use Illuminate\Http\JsonResponse;
   use Illuminate\Http\Request;
   use Illuminate\Support\Carbon;

   class BlastiqFeedController extends Controller
   {
       private const DEFAULT_LIMIT = 200;

       private const MAX_LIMIT = 500;

       public function ping(): JsonResponse
       {
           return response()->json([
               'platform' => config('app.name', 'Estate Manager'),
               'version' => '1',
               'tenant_count' => Tenant::count(),
           ]);
       }

       public function tenants(Request $request): JsonResponse
       {
           $limit = min(max((int) $request->query('limit', self::DEFAULT_LIMIT), 1), self::MAX_LIMIT);

           $query = Tenant::query()
               ->with(['plan:id,name', 'adminUser'])
               ->withCount('users')
               ->orderBy('updated_at')
               ->orderBy('id');

           if ($since = $request->query('updated_since')) {
               try {
                   // BlastIQ sends UTC; compare in the application's own timezone, or changes could be missed by the offset.
                   $query->where('updated_at', '>=', Carbon::parse((string) $since)->setTimezone(config('app.timezone')));
               } catch (\Throwable) {
                   abort(422, 'updated_since must be an ISO-8601 date-time');
               }
           }

           if ($cursor = $request->query('cursor')) {
               // The cursor is "<updated_at>|<id>" of the last item of the previous page (keyset pagination: stable, no OFFSET).
               $decoded = base64_decode((string) $cursor, true) ?: '';
               [$at, $id] = array_pad(explode('|', $decoded, 2), 2, '');
               abort_unless(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at) === 1 && ctype_digit($id), 422, 'Invalid cursor');

               $query->where(fn ($q) => $q
                   ->where('updated_at', '>', $at)
                   ->orWhere(fn ($same) => $same->where('updated_at', $at)->where('id', '>', (int) $id)));
           }

           $rows = $query->limit($limit + 1)->get();
           $hasMore = $rows->count() > $limit;
           $page = $rows->take($limit)->values();
           $last = $page->last();

           return response()->json([
               'data' => $page->map(fn (Tenant $tenant) => $this->present($tenant))->all(),
               'next_cursor' => $hasMore && $last ? base64_encode($last->updated_at->format('Y-m-d H:i:s').'|'.$last->id) : null,
           ]);
       }

       /** @return array<string, mixed> */
       private function present(Tenant $tenant): array
       {
           $status = match (true) {
               $tenant->status === 'suspended' => 'suspended',
               $tenant->trial_ends_at !== null && $tenant->trial_ends_at->isFuture() => 'trial',
               default => 'active',
           };
           $admin = $tenant->adminUser;

           return [
               'id' => (string) $tenant->id,
               'name' => $tenant->name,
               'slug' => $tenant->slug,
               'domain' => $tenant->domain,
               'status' => $status,
               'plan' => $tenant->plan?->name,
               'owner' => [
                   'name' => $admin?->name,
                   'email' => $admin?->email ?? $tenant->email,
                   'phone' => $admin?->phone,
               ],
               'created_at' => $tenant->created_at?->toIso8601String(),
               'trial_ends_at' => $tenant->trial_ends_at?->toIso8601String(),
               'users_count' => $tenant->users_count,
               'extra' => ['billing_mode' => $tenant->billing_mode],
           ];
       }
   }
   ```
6. Check it (replace the host and token):
   ```
   curl -s -H "Authorization: Bearer $TOKEN" https://estate.yourdomain.com/api/blastiq/v1/ping
   curl -s -H "Authorization: Bearer $TOKEN" "https://estate.yourdomain.com/api/blastiq/v1/tenants?limit=2"
   curl -i https://estate.yourdomain.com/api/blastiq/v1/ping        # must answer 401 without the token
   ```

## Node / Express (Quot apps)

Any Node service works the same way. `findTenants` is the one function to connect to your database; the SQL shows the keyset query (Postgres/MySQL).

```js
import express from 'express';
import crypto from 'node:crypto';

const app = express();
const TOKEN = process.env.BLASTIQ_FEED_TOKEN ?? '';
const MAX_LIMIT = 500;

// Constant-time token check; an unset token means the feed is OFF.
function requireToken(req, res, next) {
  const given = Buffer.from((req.get('authorization') ?? '').replace(/^Bearer\s+/i, ''));
  const expected = Buffer.from(TOKEN);
  if (!TOKEN || given.length !== expected.length || !crypto.timingSafeEqual(given, expected)) {
    return res.status(401).json({ message: 'Unauthorized' });
  }
  next();
}

const encodeCursor = (row) => Buffer.from(`${row.updatedAt.toISOString()}|${row.id}`).toString('base64');
function decodeCursor(text) {
  const [at, id] = Buffer.from(String(text), 'base64').toString().split('|');
  return at && /^\d+$/.test(id ?? '') && !Number.isNaN(Date.parse(at)) ? { at: new Date(at), id: Number(id) } : null;
}

app.get('/api/blastiq/v1/ping', requireToken, async (_req, res) => {
  res.json({ platform: 'Quot VMS', version: '1', tenant_count: await countTenants() });
});

app.get('/api/blastiq/v1/tenants', requireToken, async (req, res) => {
  const limit = Math.min(Math.max(parseInt(req.query.limit, 10) || 200, 1), MAX_LIMIT);
  const since = req.query.updated_since ? new Date(String(req.query.updated_since)) : null;
  if (since && Number.isNaN(since.getTime())) return res.status(422).json({ message: 'updated_since must be ISO-8601' });
  const after = req.query.cursor ? decodeCursor(req.query.cursor) : null;
  if (req.query.cursor && !after) return res.status(422).json({ message: 'Invalid cursor' });

  const rows = await findTenants({ since, after, limit: limit + 1 });
  const page = rows.slice(0, limit);

  res.json({
    data: page.map(toFeed),
    next_cursor: rows.length > limit ? encodeCursor(page[page.length - 1]) : null,
  });
});

// Map your row to the contract. Keep it small and never include secrets.
const toFeed = (t) => ({
  id: String(t.id),
  name: t.name,
  status: t.suspended ? 'suspended' : t.trialEndsAt > new Date() ? 'trial' : 'active',
  plan: t.planName,
  domain: t.domain,
  owner: { name: t.ownerName, email: t.ownerEmail, phone: t.ownerPhone },
  created_at: t.createdAt?.toISOString(),
  trial_ends_at: t.trialEndsAt?.toISOString() ?? null,
  users_count: t.usersCount,
});

// Keyset query (Postgres; MySQL: replace $1.. with ? and keep the same order):
//   SELECT ... FROM tenants
//   WHERE ($1::timestamptz IS NULL OR updated_at >= $1)
//     AND ($2::timestamptz IS NULL OR (updated_at, id) > ($2, $3))
//   ORDER BY updated_at, id
//   LIMIT $4;
async function findTenants({ since, after, limit }) { /* run the query above with your DB client */ return []; }
async function countTenants() { /* SELECT count(*) FROM tenants */ return 0; }

app.listen(process.env.PORT ?? 3000);
```

## Checklist before connecting
- [ ] The platform's address is **https** and public (BlastIQ refuses private or internal addresses and plain http).
- [ ] `/ping` and `/tenants` answer `401` without the token and `200` JSON with it.
- [ ] `status` is one of the five values; `id` never changes for a tenant.
- [ ] Owner phones include the country code where you have it.
- [ ] No passwords, API keys or payment details anywhere in the reply (only business contact facts).
- [ ] Optional: allow only your BlastIQ server's IP address to reach `/api/blastiq/`.

## Rotating a token
1. Generate a new value and put it in the platform's `.env`, then clear its config cache (`php artisan config:cache` on Laravel; restart the Node service).
2. In BlastIQ: **Tenants → Platforms → Edit** the platform, paste the new token, **Save changes**, then **Test connection**.
3. Between steps 1 and 2 syncs show "token rejected"; BlastIQ keeps the last good data and retries automatically.
