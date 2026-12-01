<?php

declare(strict_types=1);

namespace Tests\Unit\Tenants;

use App\Rules\SafePlatformUrl;
use App\Support\InternalAddress;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

final class SafePlatformUrlTest extends TestCase
{
    private function passes(string $value): bool
    {
        return Validator::make(['u' => $value], ['u' => ['required', 'string', new SafePlatformUrl]])->passes();
    }

    public function test_accepts_public_https_addresses(): void
    {
        $this->assertTrue($this->passes('https://tenants.example.com'));
        $this->assertTrue($this->passes('https://tenants.example.com:8443/base/path'));
        $this->assertTrue($this->passes('https://8.8.8.8'));
    }

    public function test_rejects_plain_http_and_other_schemes(): void
    {
        $this->assertFalse($this->passes('http://tenants.example.com'));
        $this->assertFalse($this->passes('ftp://tenants.example.com'));
        $this->assertFalse($this->passes('tenants.example.com'));
        $this->assertFalse($this->passes('javascript:alert(1)'));
        $this->assertFalse($this->passes('file:///etc/passwd'));
    }

    public function test_rejects_embedded_credentials(): void
    {
        $this->assertFalse($this->passes('https://user:secret@tenants.example.com'));
        $this->assertFalse($this->passes('https://user@tenants.example.com'));
    }

    public function test_rejects_internal_and_reserved_ip_literals(): void
    {
        foreach (['https://127.0.0.1', 'https://10.0.0.5', 'https://192.168.1.10', 'https://172.16.0.1',
            'https://169.254.169.254', 'https://[::1]', 'https://0.0.0.0'] as $url) {
            $this->assertFalse($this->passes($url), $url.' must be refused');
        }
    }

    public function test_rejects_bad_ports_and_over_long_values(): void
    {
        $this->assertFalse($this->passes('https://tenants.example.com:99999'));
        $this->assertFalse($this->passes('https://tenants.example.com/'.str_repeat('a', 300)));
    }

    public function test_plain_http_localhost_is_allowed_only_on_developer_environments(): void
    {
        $this->assertTrue($this->passes('http://localhost:8000'));        // testing environment
        $this->assertTrue($this->passes('http://127.0.0.1:8000'));

        $this->app['env'] = 'production';
        $this->assertFalse($this->passes('http://localhost:8000'));
        $this->assertFalse($this->passes('http://127.0.0.1:8000'));
        $this->assertFalse($this->passes('https://localhost'));            // resolves to loopback in production
    }

    public function test_the_shared_helper_classifies_addresses(): void
    {
        $this->assertTrue(InternalAddress::isPublicIp('8.8.8.8'));
        $this->assertFalse(InternalAddress::isPublicIp('10.1.2.3'));
        $this->assertFalse(InternalAddress::isPublicIp('127.0.0.1'));
        $this->assertTrue(InternalAddress::hostIsPublic('example.com', resolveHostnames: false));
        $this->assertFalse(InternalAddress::hostIsPublic('127.0.0.1', resolveHostnames: false));
        $this->assertFalse(InternalAddress::hostIsPublic('[::1]', resolveHostnames: false));
    }

    /** @return array<string, array{string}> */
    public static function disguisedInternalProvider(): array
    {
        return [
            'v4-mapped metadata' => ['::ffff:169.254.169.254'],
            'v4-mapped loopback' => ['::ffff:127.0.0.1'],
            'v4-mapped hex' => ['::ffff:7f00:1'],
            'v4-mapped private' => ['::ffff:10.0.0.5'],
            'v4-compatible' => ['::127.0.0.1'],
            'unspecified v6' => ['::'],
            'loopback v6' => ['::1'],
            'nat64' => ['64:ff9b::7f00:1'],
            '6to4' => ['2002:7f00:1::'],
            'teredo' => ['2001:0:4136:e378:8000:63bf:3fff:fdd2'],
            'documentation v6' => ['2001:db8::1'],
            'unique local' => ['fd00::1'],
            'link local v6' => ['fe80::1'],
            'multicast v6' => ['ff02::1'],
            'cgnat' => ['100.64.0.1'],
            'ietf protocol' => ['192.0.0.1'],
            'benchmarking' => ['198.18.0.1'],
            'documentation v4' => ['203.0.113.7'],
            'multicast v4' => ['224.0.0.1'],
            'broadcast' => ['255.255.255.255'],
        ];
    }

    /** @dataProvider disguisedInternalProvider */
    public function test_disguised_and_special_purpose_addresses_are_refused(string $ip): void
    {
        $this->assertFalse(InternalAddress::isPublicIp($ip), $ip.' must not be treated as public');
        $this->assertFalse($this->passes('https://['.$ip.']') && str_contains($ip, ':'), 'IPv6 literal URL '.$ip);
        if (! str_contains($ip, ':')) {
            $this->assertFalse($this->passes('https://'.$ip), 'IPv4 literal URL '.$ip);
        }
    }

    /** @return array<string, array{string}> */
    public static function publicProvider(): array
    {
        return [
            'google dns v4' => ['8.8.8.8'],
            'cloudflare v4' => ['1.1.1.1'],
            'public v6' => ['2606:4700:4700::1111'],
            'google v6' => ['2001:4860:4860::8888'],
            'mapped public' => ['::ffff:8.8.8.8'],
        ];
    }

    /** @dataProvider publicProvider */
    public function test_ordinary_public_addresses_are_still_accepted(string $ip): void
    {
        $this->assertTrue(InternalAddress::isPublicIp($ip), $ip.' should be public');
    }
}
