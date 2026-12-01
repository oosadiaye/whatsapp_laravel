<?php

declare(strict_types=1);

namespace App\Services\Tenants;

use App\Models\Platform;
use App\Rules\SafePlatformUrl;
use App\Support\InternalAddress;
use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Reads a platform's standard tenant feed (v1). Server-side requests go only to the address saved for the platform and
 * only after it passes the same safety rule used when it was saved (https, no embedded credentials, not internal);
 * redirects are never followed, replies are size-capped, and every failure becomes a {@see PlatformFeedException} with
 * a plain-language message (never the raw reply, never the token).
 */
class PlatformFeedClient
{
    public const API_PATH = '/api/blastiq/v1';

    public const PAGE_SIZE = 200;

    public const MAX_PAGE_ITEMS = 500;

    public const MAX_PAGES = 200;

    public const MAX_BODY_BYTES = 2 * 1024 * 1024;

    /**
     * @return array{platform: string, version: ?string, tenant_count: ?int}
     */
    public function ping(Platform $platform): array
    {
        $json = $this->get($platform, '/ping');

        $name = $json['platform'] ?? null;
        if (! is_string($name) || trim($name) === '') {
            throw new PlatformFeedException('The reply is not in the standard format: "platform" (the platform\'s name) is missing from /ping.');
        }

        $version = $json['version'] ?? null;
        $count = $json['tenant_count'] ?? null;

        return [
            'platform' => Str::limit(trim($name), 120, ''),
            'version' => is_scalar($version) ? Str::limit((string) $version, 40, '') : null,
            'tenant_count' => is_int($count) && $count >= 0 ? $count : null,
        ];
    }

    /**
     * Walk the feed page by page. Each page is normalised; malformed items are counted, not fatal.
     *
     * @return Generator<int, array{items: list<array<string, mixed>>, skipped: int, skipped_ids: list<string>}>
     */
    public function pages(Platform $platform, ?string $updatedSince = null): Generator
    {
        $cursor = null;
        $seen = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $json = $this->get($platform, '/tenants', array_filter([
                'limit' => self::PAGE_SIZE,
                'cursor' => $cursor,
                'updated_since' => $updatedSince,
            ], fn ($v) => $v !== null));

            $data = $json['data'] ?? null;
            if (! is_array($data) || ! array_is_list($data)) {
                throw new PlatformFeedException('The reply is not in the standard format: /tenants must return {"data": [ ... ], "next_cursor": ...}.');
            }
            if (count($data) > self::MAX_PAGE_ITEMS) {
                throw new PlatformFeedException('The platform sent more than '.self::MAX_PAGE_ITEMS.' tenants in one page. Lower its page size.');
            }

            $items = [];
            $skipped = 0;
            $skippedIds = [];
            foreach ($data as $raw) {
                $normalised = is_array($raw) ? TenantPayload::fromArray($raw) : null;
                if ($normalised === null) {
                    $skipped++;
                    // Remember WHICH tenant it was, so a full sync does not call it "gone" just because it was malformed once.
                    if (is_array($raw) && ($id = TenantPayload::idOf($raw)) !== null) {
                        $skippedIds[] = $id;
                    }
                } else {
                    $items[] = $normalised;
                }
            }

            yield ['items' => $items, 'skipped' => $skipped, 'skipped_ids' => $skippedIds];

            $next = $json['next_cursor'] ?? null;
            if ($next === null || $next === '') {
                return;
            }
            if (! is_string($next) || isset($seen[$next]) || strlen($next) > 512) {
                throw new PlatformFeedException('The reply is not in the standard format: "next_cursor" must be a different text each page (it repeated or was invalid).');
            }
            $seen[$next] = true;
            $cursor = $next;
        }

        throw new PlatformFeedException('The platform has more than '.self::MAX_PAGES.' pages of tenants. Contact support to raise the limit.');
    }

    /**
     * @param  array<string, scalar>  $query
     * @return array<string, mixed>
     */
    private function get(Platform $platform, string $path, array $query = []): array
    {
        $this->assertAddressIsSafe($platform);
        $token = $this->readToken($platform);

        try {
            $response = $this->request($platform, $token)->get(rtrim($platform->base_url, '/').self::API_PATH.$path, $query);
        } catch (\Throwable $e) {
            // Whatever went wrong below the HTTP layer (DNS, refused, TLS, timeout, or our own size guard).
            $why = strtolower($e->getMessage());

            if (str_contains($why, 'too large')) {
                throw new PlatformFeedException('The platform sent more data than BlastIQ accepts in one reply (limit 2 MB).');
            }

            report($e);

            throw new PlatformFeedException(str_contains($why, 'timed out') || str_contains($why, 'timeout')
                ? 'The platform took too long to answer (more than 15 seconds).'
                : 'BlastIQ could not reach the platform. Check the address, and that the platform is online.');
        }

        $this->assertSuccess($response);

        $body = $response->body();
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw new PlatformFeedException('The platform sent more data than BlastIQ accepts in one reply (limit 2 MB).');
        }

        $json = json_decode($body, true);
        if (! is_array($json)) {
            throw new PlatformFeedException('The reply is not in the standard format: it is not JSON. Is the address the platform\'s own address (not its website)?');
        }

        return $json;
    }

    /** Read the saved token; if it cannot be decrypted (the server's key changed) say so, instead of blaming the network. */
    private function readToken(Platform $platform): string
    {
        try {
            return (string) $platform->token;
        } catch (\Throwable) {
            throw new PlatformFeedException('The saved token can no longer be read (the encryption key on this server changed). Edit the platform and enter the token again.');
        }
    }

    private function request(Platform $platform, string $token): PendingRequest
    {
        return Http::withToken($token)
            ->acceptJson()
            ->withUserAgent('BlastIQ-Tenant-Sync/1')
            ->connectTimeout(8)
            ->timeout(15)
            ->withoutRedirecting()
            ->withOptions([
                // Do not ask for, or unpack, compressed replies: a small gzip body can expand to hundreds of MB in memory
                // before any size check could run.
                'decode_content' => false,
                // Refuse an oversized reply as soon as its headers arrive instead of downloading it...
                'on_headers' => function ($response): void {
                    if ((int) $response->getHeaderLine('Content-Length') > self::MAX_BODY_BYTES) {
                        throw new \RuntimeException('too large');
                    }
                },
                // ...and abort mid-download when a reply with no Content-Length (chunked, or lying) passes the limit.
                'progress' => function ($downloadTotal, $downloaded): void {
                    if ($downloaded > self::MAX_BODY_BYTES) {
                        throw new \RuntimeException('too large');
                    }
                },
                'curl' => $this->pinnedCurlOptions((string) $platform->base_url),
            ]);
    }

    /**
     * Connect to the very address that passed the safety check. Without this the check resolves the name once and curl
     * resolves it again for the connection, so a hostname with a zero TTL could answer "public" to the first lookup and
     * "169.254.169.254" to the second (DNS rebinding).
     *
     * @return array<int, mixed> curl options (empty where pinning does not apply: tests, IP literals)
     */
    protected function pinnedCurlOptions(string $baseUrl): array
    {
        if (app()->environment('testing')) {
            return [];
        }

        $parts = parse_url($baseUrl);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            return []; // an IP literal needs no lookup (and was already checked as an address)
        }

        $public = array_values(array_filter($this->resolveHost($host), fn (string $ip): bool => InternalAddress::isPublicIp($ip)));
        if ($public === []) {
            throw new PlatformFeedException('The platform\'s address does not resolve to a public address. Check the name and that its DNS is set up.');
        }

        $port = (int) ($parts['port'] ?? (($parts['scheme'] ?? 'https') === 'http' ? 80 : 443));

        return [CURLOPT_RESOLVE => [$host.':'.$port.':'.$public[0]]];
    }

    /** @return list<string> */
    protected function resolveHost(string $host): array
    {
        return InternalAddress::resolve($host);
    }

    /** The saved address is re-checked before EVERY call: DNS can change after it was first accepted. */
    private function assertAddressIsSafe(Platform $platform): void
    {
        $unsafe = Validator::make(['address' => $platform->base_url], ['address' => ['required', new SafePlatformUrl]])->fails();
        if ($unsafe) {
            throw new PlatformFeedException('The platform\'s address is not allowed (it must be a public https address). Edit the platform and save a valid address.');
        }
    }

    private function assertSuccess(Response $response): void
    {
        $status = $response->status();

        if ($response->successful()) {
            return;
        }

        $message = match (true) {
            $status === 401 || $status === 403 => 'The platform rejected the token. Check the token in BlastIQ and on the platform.',
            $status === 404 => 'The feed was not found at that address. The platform must serve '.self::API_PATH.'/ping and '.self::API_PATH.'/tenants (see the integration kit).',
            $status === 429 => 'The platform is limiting requests right now. BlastIQ will try again later.',
            $status >= 300 && $status < 400 => 'The address redirects somewhere else. Save the final address (BlastIQ does not follow redirects).',
            $status >= 500 => 'The platform had an error while answering. Try again shortly.',
            default => 'The platform answered with an unexpected status (HTTP '.$status.').',
        };

        throw new PlatformFeedException($message, $status);
    }
}
