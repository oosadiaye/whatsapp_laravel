<?php

declare(strict_types=1);

namespace App\Services\Tenants;

use App\Models\PlatformTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Turns one untrusted tenant object from a platform's feed into attributes for a PlatformTenant row, or null when the
 * item is unusable (missing id / name / status). Every string is trimmed and cut to its column size, so a hostile or
 * sloppy feed can never overflow a column or smuggle markup that the screens would not escape anyway.
 */
final class TenantPayload
{
    public const MAX_EXTRA_BYTES = 4096;

    /** A sane ceiling that also fits the unsigned INT column (MySQL rejects an overflow with an error, SQLite does not). */
    public const MAX_USERS_COUNT = 100_000_000;

    /** Dates outside this window are treated as missing: MySQL DATETIME rejects the extremes and nobody signed up in 1900. */
    private const MIN_YEAR = 1970;

    private const MAX_YEAR = 2100;

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>|null
     */
    public static function fromArray(array $raw): ?array
    {
        $id = self::scalarId($raw['id'] ?? null);
        $name = self::text($raw['name'] ?? null, 190);
        $statusRaw = self::text($raw['status'] ?? null, 32);

        if ($id === null || $name === null || $statusRaw === null) {
            return null;
        }

        $status = Str::lower($statusRaw);
        $owner = is_array($raw['owner'] ?? null) ? $raw['owner'] : [];

        return [
            'external_id' => $id,
            'name' => $name,
            'slug' => self::text($raw['slug'] ?? null, 120),
            'domain' => self::text($raw['domain'] ?? null, 190),
            'url' => self::httpsUrl($raw['url'] ?? null),
            'status' => in_array($status, PlatformTenant::STATUSES, true) ? $status : PlatformTenant::STATUS_UNKNOWN,
            'plan' => self::text($raw['plan'] ?? null, 120),
            'owner_name' => self::text($owner['name'] ?? null, 190),
            'owner_email' => self::email($owner['email'] ?? null),
            'owner_phone' => self::phone($owner['phone'] ?? null),
            'remote_created_at' => self::date($raw['created_at'] ?? null),
            'trial_ends_at' => self::date($raw['trial_ends_at'] ?? null),
            'last_active_at' => self::date($raw['last_active_at'] ?? null),
            'users_count' => self::count($raw['users_count'] ?? null),
            'extra' => self::extra($raw['extra'] ?? null),
        ];
    }

    /**
     * The id of an item even when the rest of it is unusable (null when it has none). A full sync uses this to avoid
     * calling a tenant "gone" just because the platform sent it malformed this time.
     *
     * @param  array<string, mixed>  $raw
     */
    public static function idOf(array $raw): ?string
    {
        return self::scalarId($raw['id'] ?? null);
    }

    private static function scalarId(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_string($value)) {
            $value = trim($value);

            return $value !== '' && mb_strlen($value) <= 120 ? $value : null;
        }

        return null; // bool, float, array, null: not a usable identifier
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $text = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value) ?? '');

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    private static function email(mixed $value): ?string
    {
        $email = self::text($value, 190);
        if ($email === null) {
            return null;
        }
        $email = Str::lower($email);

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    private static function phone(mixed $value): ?string
    {
        $phone = self::text($value, 32);

        return $phone !== null && preg_match('/^[+0-9][0-9 ()\-.]{3,31}$/', $phone) === 1 ? $phone : null;
    }

    private static function httpsUrl(mixed $value): ?string
    {
        $url = self::text($value, 500);

        return $url !== null && preg_match('~^https://~i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
    }

    private static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        $value = trim($value);

        // ISO-8601 only (2026-12-01, 2026-12-01T10:00:00Z, 2026-12-01 10:00:00+01:00). Carbon would also accept "now",
        // "tomorrow" or "+1 week", which change every time they are read and would make the row look updated forever.
        if (preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/', $value) !== 1) {
            return null;
        }

        try {
            $date = Carbon::parse($value)->utc();
        } catch (\Throwable) {
            return null;
        }

        return $date->year >= self::MIN_YEAR && $date->year <= self::MAX_YEAR ? $date : null;
    }

    private static function count(mixed $value): ?int
    {
        $number = is_int($value) ? $value : (is_string($value) && ctype_digit($value) && strlen($value) <= 12 ? (int) $value : null);

        return $number !== null && $number >= 0 && $number <= self::MAX_USERS_COUNT ? $number : null;
    }

    /** @return array<string, mixed>|null */
    private static function extra(mixed $value): ?array
    {
        if (! is_array($value) || $value === [] || array_is_list($value)) {
            return null;
        }
        $json = json_encode($value);

        return $json !== false && strlen($json) <= self::MAX_EXTRA_BYTES ? $value : null;
    }
}
