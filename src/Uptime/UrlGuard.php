<?php

declare(strict_types=1);

namespace Bliptrace\Core\Uptime;

use Bliptrace\Core\Exceptions\UnsafeUrlException;

/**
 * SSRF guard for uptime monitors. A URL passes only if it is http(s), carries no
 * credentials, and EVERY address its host resolves to is public. It is run when a
 * monitor is saved and again before each check, and the check is pinned to the
 * address checked here, so DNS that later points at an internal address is refused.
 */
class UrlGuard
{
    public const MAX_LENGTH = 2048;

    /** Blocked ranges beyond PHP's private/reserved flags (CGNAT, multicast, test nets…). */
    private const BLOCKED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
        '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '::/128', '::1/128', '::ffff:0:0/96', '64:ff9b::/96', '100::/64', '2001:db8::/32',
        '2002::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    public function __construct(private readonly HostResolver $resolver) {}

    /** @throws UnsafeUrlException */
    public function check(string $url): ResolvedTarget
    {
        $url = trim($url);

        if ($url === '' || strlen($url) > self::MAX_LENGTH) {
            throw new UnsafeUrlException('The URL must be 1 to '.self::MAX_LENGTH.' characters.');
        }

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if ($parts === false || ! in_array($scheme, ['http', 'https'], true)) {
            throw new UnsafeUrlException('Only http and https URLs can be monitored.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeUrlException('Remove the username and password from the URL.');
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '') {
            throw new UnsafeUrlException('The URL has no host.');
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->resolver->resolve($host);

        if ($ips === []) {
            throw new UnsafeUrlException("The host {$host} does not resolve.");
        }

        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                throw new UnsafeUrlException("The host {$host} points at a private or reserved address, which cannot be monitored.");
            }
        }

        return new ResolvedTarget($url, $host, $port, $ips[0]);
    }

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $packed = inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        foreach (self::BLOCKED as $cidr) {
            if (self::inRange($packed, $cidr)) {
                return false;
            }
        }

        return true;
    }

    private static function inRange(string $packed, string $cidr): bool
    {
        [$subnet, $bits] = explode('/', $cidr);
        $net = inet_pton($subnet);

        if ($net === false || strlen($net) !== strlen($packed)) {
            return false;
        }

        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);

        if (substr($packed, 0, $bytes) !== substr($net, 0, $bytes)) {
            return false;
        }

        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$bytes]) & $mask) === (ord($net[$bytes]) & $mask);
    }
}
