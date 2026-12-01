<?php

declare(strict_types=1);

namespace Tests\Feature\Tenants;

use App\Models\Platform;
use App\Services\Tenants\PlatformFeedClient;
use App\Services\Tenants\PlatformFeedException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PlatformFeedClientTest extends TestCase
{
    use RefreshDatabase;

    private Platform $platform;

    private PlatformFeedClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platform = Platform::factory()->create(['base_url' => 'https://estate.example.com/', 'token' => 'tok_secret_123']);
        $this->client = new PlatformFeedClient;
    }

    private function tenant(int $id, array $over = []): array
    {
        return array_merge(['id' => $id, 'name' => "Tenant $id", 'status' => 'active'], $over);
    }

    private function assertFeedFails(callable $call, string $contains): void
    {
        try {
            $call();
            $this->fail('Expected a PlatformFeedException containing: '.$contains);
        } catch (PlatformFeedException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());
            $this->assertStringNotContainsString('tok_secret_123', $e->getMessage());
        }
    }

    public function test_ping_reads_the_platform_and_sends_the_token_as_a_bearer_header(): void
    {
        Http::fake(['estate.example.com/*' => Http::response(['platform' => 'Estate Manager', 'version' => '1', 'tenant_count' => 42])]);

        $ping = $this->client->ping($this->platform);

        $this->assertSame(['platform' => 'Estate Manager', 'version' => '1', 'tenant_count' => 42], $ping);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://estate.example.com/api/blastiq/v1/ping'
            && $r->hasHeader('Authorization', 'Bearer tok_secret_123')
            && $r->hasHeader('Accept', 'application/json')
            && str_contains($r->header('User-Agent')[0] ?? '', 'BlastIQ-Tenant-Sync'));
    }

    public function test_ping_without_a_platform_name_is_a_format_error(): void
    {
        Http::fake(['*' => Http::response(['version' => '1'])]);

        $this->assertFeedFails(fn () => $this->client->ping($this->platform), 'not in the standard format');
    }

    public function test_pages_follow_the_cursor_and_send_the_watermark_and_limit(): void
    {
        Http::fake(['estate.example.com/*' => Http::sequence()
            ->push(['data' => [$this->tenant(1), $this->tenant(2)], 'next_cursor' => 'c2'])
            ->push(['data' => [$this->tenant(3), ['id' => 4]], 'next_cursor' => null])]);

        $pages = iterator_to_array($this->client->pages($this->platform, '2026-11-01T00:00:00Z'), false);

        $this->assertCount(2, $pages);
        $this->assertSame(['1', '2'], array_column($pages[0]['items'], 'external_id'));
        $this->assertSame(['3'], array_column($pages[1]['items'], 'external_id'));
        $this->assertSame(1, $pages[1]['skipped']);                        // the item without name/status
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'limit=200') && str_contains($r->url(), 'updated_since=2026-11-01') && ! str_contains($r->url(), 'cursor='));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'cursor=c2'));
    }

    public function test_a_cursor_that_repeats_stops_the_loop(): void
    {
        Http::fake(['*' => Http::response(['data' => [$this->tenant(1)], 'next_cursor' => 'same'])]);

        $this->assertFeedFails(fn () => iterator_to_array($this->client->pages($this->platform), false), 'next_cursor');
    }

    public function test_wrong_shapes_are_format_errors(): void
    {
        foreach ([['rows' => []], ['data' => 'x'], ['data' => ['a' => 1]], []] as $body) {
            Http::fake(['*' => Http::response($body)]);
            $this->assertFeedFails(fn () => iterator_to_array($this->client->pages($this->platform), false), 'not in the standard format');
        }
    }

    public function test_a_non_json_reply_says_to_use_the_platforms_own_address(): void
    {
        Http::fake(['*' => Http::response('<html>Welcome to my website</html>', 200)]);

        $this->assertFeedFails(fn () => $this->client->ping($this->platform), 'not JSON');
    }

    public function test_a_page_with_too_many_items_is_refused(): void
    {
        $data = array_map(fn ($i) => $this->tenant($i), range(1, 501));
        Http::fake(['*' => Http::response(['data' => $data, 'next_cursor' => null])]);

        $this->assertFeedFails(fn () => iterator_to_array($this->client->pages($this->platform), false), 'more than 500');
    }

    public function test_an_oversized_reply_is_refused(): void
    {
        Http::fake(['*' => Http::response(str_repeat('a', PlatformFeedClient::MAX_BODY_BYTES + 10), 200)]);

        $this->assertFeedFails(fn () => $this->client->ping($this->platform), 'limit 2 MB');
    }

    /** @dataProvider failureProvider */
    public function test_http_failures_are_explained_in_plain_language(int $status, string $contains): void
    {
        Http::fake(['*' => Http::response(['error' => 'secret internal detail'], $status)]);

        try {
            $this->client->ping($this->platform);
            $this->fail('expected failure');
        } catch (PlatformFeedException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());
            $this->assertStringNotContainsString('secret internal detail', $e->getMessage());   // never the raw body
            $this->assertSame($status, $e->httpStatus);
        }
    }

    /** @return array<string, array{int, string}> */
    public static function failureProvider(): array
    {
        return [
            '401' => [401, 'rejected the token'],
            '403' => [403, 'rejected the token'],
            '404' => [404, 'feed was not found'],
            '429' => [429, 'limiting requests'],
            '500' => [500, 'error while answering'],
            '503' => [503, 'error while answering'],
            '418' => [418, 'unexpected status (HTTP 418)'],
        ];
    }

    public function test_redirects_are_reported_not_followed(): void
    {
        Http::fake([
            'estate.example.com/*' => Http::response('', 302, ['Location' => 'https://elsewhere.example.com/api/blastiq/v1/ping']),
            'elsewhere.example.com/*' => Http::response(['platform' => 'x']),
        ]);

        $this->assertFeedFails(fn () => $this->client->ping($this->platform), 'redirects');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'elsewhere.example.com'));
    }

    public function test_connection_problems_and_timeouts_have_their_own_messages(): void
    {
        $problem = 'cURL error 6: Could not resolve host';
        // One fake whose failure text we change between calls (a second Http::fake() would not replace the first).
        Http::fake(function () use (&$problem) {
            throw new ConnectionException($problem);
        });

        $this->assertFeedFails(fn () => $this->client->ping($this->platform), 'could not reach the platform');

        $problem = 'cURL error 28: Operation timed out after 15000 milliseconds';
        $this->assertFeedFails(fn () => $this->client->ping($this->platform), 'took too long');
    }

    public function test_an_internal_address_is_refused_before_any_request_is_made(): void
    {
        Http::fake();
        $this->platform->forceFill(['base_url' => 'https://169.254.169.254'])->save();

        $this->assertFeedFails(fn () => $this->client->ping($this->platform), 'not allowed');
        Http::assertNothingSent();
    }

    public function test_the_token_is_sent_only_in_the_authorization_header(): void
    {
        Http::fake(['*' => Http::response(['data' => [], 'next_cursor' => null])]);

        iterator_to_array($this->client->pages($this->platform), false);

        Http::assertSent(fn (Request $r) => ! str_contains($r->url(), 'tok_secret_123') && ! str_contains(json_encode($r->data()), 'tok_secret_123'));
    }
}
