<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The one place that decides whether a network address points at internal infrastructure (loopback, link-local incl.
 * the 169.254.169.254 cloud metadata address, RFC1918/ULA private, carrier-grade NAT, benchmarking/documentation and other
 * reserved ranges). Used wherever the app is asked to open a connection to an address a person typed in, so those
 * features cannot be turned into an internal port scanner (SSRF).
 *
 * PHP's FILTER_FLAG_NO_PRIV_RANGE / NO_RES_RANGE alone are not enough: they let IPv4-in-IPv6 forms such as
 * ::ffff:169.254.169.254, NAT64 / 6to4 addresses and carrier-grade NAT through. So IPv4 is checked against an explicit
 * deny list, an IPv6 address that merely wraps an IPv4 address is judged as that IPv4 address, and only global-unicast
 * IPv6 (2000::/3, minus a few tunnelling and documentation blocks) is accepted.
 */
final class InternalAddress
{
    /** @var list<array{string, int}> IPv4 blocks that are never a legitimate public destination (beyond PHP's own flags). */
    private const IPV4_DENY = [
        ['0.0.0.0', 8],        // "this" network
        ['10.0.0.0', 8],       // private
        ['100.64.0.0', 10],    // carrier-grade NAT
        ['127.0.0.0', 8],      // loopback
        ['169.254.0.0', 16],   // link-local, cloud metadata
        ['172.16.0.0', 12],    // private
        ['192.0.0.0', 24],     // IETF protocol assignments
        ['192.0.2.0', 24],     // documentation
        ['192.88.99.0', 24],   // 6to4 relay
        ['192.168.0.0', 16],   // private
        ['198.18.0.0', 15],    // benchmarking
        ['198.51.100.0', 24],  // documentation
        ['203.0.113.0', 24],   // documentation
        ['224.0.0.0', 4],      // multicast
        ['240.0.0.0', 4],      // reserved, incl. broadcast
    ];

    public static function isPublicIp(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        return strlen($packed) === 4 ? self::ipv4IsPublic($packed) : self::ipv6IsPublic($packed);
    }

    /**
     * Resolve a hostname to its A and AAAA addresses.
     *
     * @return list<string>
     */
    public static function resolve(string $host): array
    {
        $ips = [];

        $a = @gethostbynamel($host);
        if (is_array($a)) {
            $ips = array_merge($ips, $a);
        }

        $aaaa = @dns_get_record($host, DNS_AAAA);
        if (is_array($aaaa)) {
            foreach ($aaaa as $record) {
                if (! empty($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        return array_values($ips);
    }

    /**
     * True when the host (IP literal, or hostname after resolving EVERY address) is safe to connect to.
     * A hostname that does not resolve at all is treated as unsafe: the connection would fail anyway.
     */
    public static function hostIsPublic(string $host, bool $resolveHostnames = true): bool
    {
        $host = trim($host, '[]');

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isPublicIp($host);
        }
        if (! $resolveHostnames) {
            return true;
        }

        $ips = self::resolve($host);
        if ($ips === []) {
            return false;
        }
        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                return false;
            }
        }

        return true;
    }

    private static function ipv4IsPublic(string $packed): bool
    {
        $long = unpack('N', $packed)[1];

        foreach (self::IPV4_DENY as [$base, $bits]) {
            $mask = $bits === 0 ? 0 : (~0 << (32 - $bits)) & 0xFFFFFFFF;
            if (($long & $mask) === (ip2long($base) & $mask)) {
                return false;
            }
        }

        return true;
    }

    private static function ipv6IsPublic(string $packed): bool
    {
        // IPv4-mapped (::ffff:a.b.c.d) and IPv4-compatible (::a.b.c.d, including :: and ::1) addresses are an IPv4 address in
        // disguise: curl on a dual-stack Linux host connects to the embedded IPv4 address. Judge that one.
        $prefix = substr($packed, 0, 12);
        if ($prefix === str_repeat("\0", 10)."\xff\xff" || $prefix === str_repeat("\0", 12)) {
            return self::ipv4IsPublic(substr($packed, 12));
        }

        // Only global unicast (2000::/3) can be a normal public destination; this already excludes fc00::/7 (ULA),
        // fe80::/10 (link-local), ff00::/8 (multicast), 64:ff9b::/96 (NAT64) and the rest.
        if ((ord($packed[0]) & 0xE0) !== 0x20) {
            return false;
        }

        $words = unpack('n2', $packed); // first two 16-bit groups
        $first = $words[1];
        $second = $words[2];

        return ! (
            $first === 0x2002                                  // 6to4: embeds an IPv4 address that could be internal
            || ($first === 0x2001 && ($second === 0x0000      // Teredo
                || $second === 0x0db8                          // documentation
                || ($second & 0xFFF0) === 0x0010))             // ORCHID
        );
    }
}
