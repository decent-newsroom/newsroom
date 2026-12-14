<?php

declare(strict_types=1);

namespace App\Api\Books\Http;

use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class BooksApiRateLimiter
{
    private const WINDOW_SECONDS = 60;
    private const MAX_CLIENTS_PER_SHARD = 1024;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly string $directory,
        private readonly int $requestsPerMinute,
        private readonly int $expensiveRequestsPerMinute,
    ) {
        if ($directory === '' || $requestsPerMinute < 1 || $expensiveRequestsPerMinute < 1) {
            throw new \InvalidArgumentException('Books API rate limits and storage directory must be configured.');
        }
    }

    /** Returns the Retry-After delay in seconds, or zero when the request is allowed. */
    public function consume(string $clientIp, bool $expensive): int
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Could not create the Books API rate-limit directory.');
        }

        $address = $clientIp === '' ? '' : (inet_pton($clientIp) ?: $clientIp);
        $client = hash('sha256', $address);
        // A fixed set of 256 shards bounds the files created by new client addresses.
        $shard = $this->directory.'/'.substr($client, 0, 2);
        $lock = @fopen($shard.'.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Could not open the Books API rate-limit lock.');
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Could not acquire the Books API rate-limit lock.');
            }

            $now = $this->clock->now()->getTimestamp();
            $window = intdiv($now, self::WINDOW_SECONDS);
            $clients = $this->readWindow($shard.'.json', $window);
            [$requests, $expensiveRequests] = $clients[$client] ?? [0, 0];

            if ($requests >= $this->requestsPerMinute
                || ($expensive && $expensiveRequests >= $this->expensiveRequestsPerMinute)
                || ($requests === 0 && count($clients) >= self::MAX_CLIENTS_PER_SHARD)
            ) {
                return self::WINDOW_SECONDS - $now % self::WINDOW_SECONDS;
            }

            $clients[$client] = [$requests + 1, $expensiveRequests + (int) $expensive];
            $state = json_encode(['window' => $window, 'clients' => $clients], JSON_THROW_ON_ERROR);
            $temporary = $shard.'.tmp';
            // Replace the counters atomically while holding the separate lock file.
            if (@file_put_contents($temporary, $state) !== strlen($state) || !@rename($temporary, $shard.'.json')) {
                throw new \RuntimeException('Could not save the Books API rate-limit counters.');
            }

            return 0;
        } finally {
            fclose($lock);
        }
    }

    /** @return array<string, array{int, int}> */
    private function readWindow(string $path, int $window): array
    {
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return [];
        }

        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException('Could not read the Books API rate-limit counters.');
        }

        $state = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        if (!is_int($state['window'] ?? null) || !is_array($state['clients'] ?? null)) {
            throw new \RuntimeException('Invalid Books API rate-limit counters.');
        }

        return $state['window'] === $window ? $state['clients'] : [];
    }
}
