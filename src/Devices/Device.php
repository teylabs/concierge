<?php

namespace Tey\Concierge\Devices;

use Carbon\CarbonImmutable;

/**
 * One of a person's signed-in devices, as Concierge::devicesOf() lists it. Its session id and HMAC never leave the server; `ipPrefix` is the
 * network's /24 or /48, and `country` is set only when concierge.devices.country_header names Cloudflare's header.
 */
final readonly class Device
{
    public function __construct(
        public int $id,
        public ?string $browser,
        public ?string $platform,
        public ?string $ipPrefix,
        public ?string $country,
        public bool $remembered,
        public CarbonImmutable $signedInAt,
        public CarbonImmutable $lastSeenAt,
        public bool $current,
    ) {}

    /** "Chrome on macOS", "Safari", "Browser on Linux", or "Unknown device". */
    public function description(): string
    {
        return $this->browser === null && $this->platform === null ? 'Unknown device' : ($this->browser ?? 'Browser').($this->platform === null ? '' : ' on '.$this->platform);
    }
}
