<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Compatibility envelope for monitor fetches queued before retirement.
 */
final class FetchRelayMonitorEventsMessage
{
    public function __construct(
        public readonly string $pubkeyHex,
    ) {}
}

