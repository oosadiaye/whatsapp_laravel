<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\InternalAddress;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The address of a connected platform's feed. BlastIQ will make server-side requests to whatever is entered here, so
 * it must be https, carry no embedded credentials, and must not point at internal infrastructure (SSRF).
 *
 * Plain http is accepted only for localhost / 127.0.0.1 and only in the local and testing environments, so a feed can be
 * tried on a developer machine.
 */
class SafePlatformUrl implements ValidationRule
{
    public const MAX_LENGTH = 255;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return; // required/string rules own emptiness
        }

        if (strlen($value) > self::MAX_LENGTH) {
            $fail('The :attribute is too long.');

            return;
        }

        $parts = parse_url(trim($value));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($host === '' || ! in_array($scheme, ['https', 'http'], true)) {
            $fail('The :attribute must be a full web address starting with https://');

            return;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            $fail('The :attribute must not contain a username or password. Put the secret in the token field.');

            return;
        }
        if (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535)) {
            $fail('The :attribute has an invalid port.');

            return;
        }

        // The developer exception is deliberately narrow: plain http, to localhost or 127.0.0.1, on a dev machine only.
        $devHost = $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true) && app()->environment(['local', 'testing']);
        if ($devHost) {
            return; // developer machine
        }

        if ($scheme !== 'https') {
            $fail('The :attribute must start with https:// (plain http is not accepted).');

            return;
        }

        // Hostnames are resolved outside the testing environment, which keeps the suite free of network calls.
        if (! InternalAddress::hostIsPublic($host, resolveHostnames: ! app()->environment('testing'))) {
            $fail('The :attribute points at a private, internal or unresolvable address.');
        }
    }
}
