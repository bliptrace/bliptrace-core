<?php

declare(strict_types=1);

namespace Bliptrace\Core\Uptime;

/** Resolves a host name to its IP addresses; swapped for a fake in tests. */
interface HostResolver
{
    /** @return list<string> IPv4 and IPv6 addresses; empty when the name does not resolve */
    public function resolve(string $host): array;
}
