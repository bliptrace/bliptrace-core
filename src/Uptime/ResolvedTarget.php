<?php

declare(strict_types=1);

namespace Bliptrace\Core\Uptime;

/** A URL that passed UrlGuard, with the public address the request must go to. */
final readonly class ResolvedTarget
{
    public function __construct(
        public string $url,
        public string $host,
        public int $port,
        public string $ip,
    ) {}

    /** cURL --resolve entry that pins the request to the checked address (no rebinding). */
    public function curlResolve(): string
    {
        $ip = str_contains($this->ip, ':') ? '['.$this->ip.']' : $this->ip;

        return $this->host.':'.$this->port.':'.$ip;
    }
}
