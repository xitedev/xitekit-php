<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

/**
 * Whether an address is globally routable unicast (D243 item 4, SSRF): IPv4 minus the special
 * ranges of RFC 6890 and its successors; IPv6 only `2000::/3` minus `2001::/23`,
 * `2001:db8::/32`, `2002::/16` and `3fff::/20` (so IPv4-mapped, NAT64, unique-local,
 * link-local, multicast and unspecified addresses are refused).
 */
final class Ip
{
    private const array V4_SPECIAL = [
        ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
        ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24], ['192.168.0.0', 16],
        ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
    ];

    private const array V6_SPECIAL = [['2001::', 23], ['2001:db8::', 32], ['2002::', 16], ['3fff::', 20]];

    private function __construct() {}

    public static function isGlobalUnicast(string $ip): bool
    {
        // Older inet_pton stops at a NUL byte, newer throws: refuse it before parsing.
        if ($ip === '' || str_contains($ip, "\0")) {
            return false;
        }
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 4) {
            foreach (self::V4_SPECIAL as [$net, $bits]) {
                if (self::within($packed, (string) inet_pton($net), $bits)) {
                    return false;
                }
            }

            return true;
        }
        if (! self::within($packed, (string) inet_pton('2000::'), 3)) {
            return false;
        }
        foreach (self::V6_SPECIAL as [$net, $bits]) {
            if (self::within($packed, (string) inet_pton($net), $bits)) {
                return false;
            }
        }

        return true;
    }

    private static function within(string $ip, string $net, int $bits): bool
    {
        if (strlen($ip) !== strlen($net)) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (substr($ip, 0, $bytes) !== substr($net, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($ip[$bytes]) & $mask) === (ord($net[$bytes]) & $mask);
    }
}
