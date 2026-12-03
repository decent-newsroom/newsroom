<?php

declare(strict_types=1);

namespace App\Message;

/** Compatibility payload for queued jobs from the retired relay feed. */
#[\AllowDynamicProperties]
final class StartRelayFeedMessage
{
    public function __construct(
        public readonly string $relayUrl,
        public readonly string $relayKey,
    ) {}
}
