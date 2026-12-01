<?php

declare(strict_types=1);

namespace Tests\Unit\Tenants;

use App\Services\Tenants\TenantPayload;
use Tests\TestCase;

final class TenantPayloadTest extends TestCase
{
    /** @param array<string, mixed> $over */
    private function raw(array $over = []): array
    {
        return array_merge(['id' => 42, 'name' => 'Palm Estate', 'status' => 'active'], $over);
    }

    public function test_a_minimal_tenant_is_accepted_and_ids_become_strings(): void
    {
        $t = TenantPayload::fromArray($this->raw());

        $this->assertSame('42', $t['external_id']);
        $this->assertSame('Palm Estate', $t['name']);
        $this->assertSame('active', $t['status']);
        $this->assertNull($t['owner_email']);
        $this->assertNull($t['extra']);
    }

    public function test_items_missing_a_required_field_or_with_bad_ids_are_rejected(): void
    {
        $this->assertNull(TenantPayload::fromArray(['name' => 'x', 'status' => 'active']));
        $this->assertNull(TenantPayload::fromArray(['id' => 1, 'status' => 'active']));
        $this->assertNull(TenantPayload::fromArray(['id' => 1, 'name' => 'x']));
        $this->assertNull(TenantPayload::fromArray($this->raw(['id' => ['a']])));
        $this->assertNull(TenantPayload::fromArray($this->raw(['id' => true])));
        $this->assertNull(TenantPayload::fromArray($this->raw(['id' => str_repeat('x', 121)])));
        $this->assertNull(TenantPayload::fromArray($this->raw(['name' => '   '])));
    }

    public function test_unknown_statuses_become_unknown_and_case_is_ignored(): void
    {
        $this->assertSame('unknown', TenantPayload::fromArray($this->raw(['status' => 'frozen']))['status']);
        $this->assertSame('trial', TenantPayload::fromArray($this->raw(['status' => ' TRIAL ']))['status']);
    }

    public function test_strings_are_trimmed_cleaned_and_cut_to_their_column_size(): void
    {
        $t = TenantPayload::fromArray($this->raw([
            'name' => "  Palm\x00 Estate\n  ".str_repeat('z', 400), 'plan' => str_repeat('p', 300), 'domain' => str_repeat('d', 300),
        ]));

        $this->assertSame(190, mb_strlen($t['name']));
        $this->assertStringNotContainsString("\x00", $t['name']);
        $this->assertSame(120, mb_strlen($t['plan']));
        $this->assertSame(190, mb_strlen($t['domain']));
    }

    public function test_owner_fields_are_validated_individually(): void
    {
        $good = TenantPayload::fromArray($this->raw(['owner' => ['name' => 'Ada', 'email' => 'ADA@Example.COM', 'phone' => '+234 801 234 5678']]));
        $this->assertSame('ada@example.com', $good['owner_email']);
        $this->assertSame('+234 801 234 5678', $good['owner_phone']);
        $this->assertSame('Ada', $good['owner_name']);

        $bad = TenantPayload::fromArray($this->raw(['owner' => ['name' => 'Bob', 'email' => 'not-an-email', 'phone' => 'call me <b>']]));
        $this->assertNull($bad['owner_email']);
        $this->assertNull($bad['owner_phone']);
        $this->assertSame('Bob', $bad['owner_name']);

        $this->assertNull(TenantPayload::fromArray($this->raw(['owner' => 'Ada']))['owner_name']);
    }

    public function test_url_must_be_https(): void
    {
        $this->assertSame('https://app.example.com/t/1', TenantPayload::fromArray($this->raw(['url' => 'https://app.example.com/t/1']))['url']);
        $this->assertNull(TenantPayload::fromArray($this->raw(['url' => 'http://app.example.com']))['url']);
        $this->assertNull(TenantPayload::fromArray($this->raw(['url' => 'javascript:alert(1)']))['url']);
    }

    public function test_dates_and_counts(): void
    {
        $t = TenantPayload::fromArray($this->raw([
            'created_at' => '2026-01-02T03:04:05+01:00', 'trial_ends_at' => 'not a date', 'last_active_at' => '', 'users_count' => '12',
        ]));

        $this->assertSame('2026-01-02 02:04:05', $t['remote_created_at']->toDateTimeString());
        $this->assertNull($t['trial_ends_at']);
        $this->assertNull($t['last_active_at']);
        $this->assertSame(12, $t['users_count']);
        $this->assertNull(TenantPayload::fromArray($this->raw(['users_count' => -3]))['users_count']);
        $this->assertNull(TenantPayload::fromArray($this->raw(['users_count' => 'many']))['users_count']);
    }

    public function test_extra_must_be_a_small_object(): void
    {
        $this->assertSame(['units' => 120], TenantPayload::fromArray($this->raw(['extra' => ['units' => 120]]))['extra']);
        $this->assertNull(TenantPayload::fromArray($this->raw(['extra' => ['a', 'b']]))['extra']);          // list, not object
        $this->assertNull(TenantPayload::fromArray($this->raw(['extra' => 'text']))['extra']);
        $this->assertNull(TenantPayload::fromArray($this->raw(['extra' => ['blob' => str_repeat('x', 5000)]]))['extra']);
    }
}
