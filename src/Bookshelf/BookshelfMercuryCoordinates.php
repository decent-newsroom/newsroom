<?php

declare(strict_types=1);

namespace App\Bookshelf;

use DecentNewsroom\BookshelfBundle\Service\Mercury\Model\MercuryEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Reads enough of an exact Mercury coordinate to resolve equal-time revisions. */
final readonly class BookshelfMercuryCoordinates
{
    private const LIMIT = 16;

    public function __construct(
        private HttpClientInterface $http,
        private LoggerInterface $logger,
        #[Autowire('%bookshelf.mercury_api_base_url%')]
        private string $baseUrl,
    ) {}

    /** @return list<object> */
    public function find(int $kind, string $pubkey, string $identifier): array
    {
        if (trim($identifier) === '') {
            return [];
        }

        return $this->findBatch($kind, $pubkey, [$identifier], self::LIMIT) ?? [];
    }

    /** @param list<string> $identifiers @return list<object>|null Null means the provider failed. */
    public function findBatch(int $kind, string $pubkey, array $identifiers, int $limit): ?array
    {
        try {
            $payload = $this->http->request('POST', rtrim($this->baseUrl, '/') . '/api/events/filter', [
                'headers' => ['Accept' => 'application/json'],
                'json' => ['kinds' => [$kind], 'authors' => [$pubkey], '#d' => $identifiers, 'limit' => $limit],
                'timeout' => 2.0,
                'max_duration' => 2.0,
            ])->toArray();
        } catch (ExceptionInterface $exception) {
            $this->logger->warning('Could not resolve a Bookshelf coordinate from Mercury.', ['exception' => $exception]);

            return null;
        }

        $rows = array_is_list($payload) ? $payload : ($payload['data'] ?? null);
        if (!is_array($rows) || !array_is_list($rows)) {
            return null;
        }

        // Mercury sorts by timestamp, so only the ties at a full batch's
        // cutoff may be incomplete. Leave those coordinates for the relay.
        $cutoff = count($rows) >= $limit ? ($rows[array_key_last($rows)]['created_at'] ?? null) : null;
        if (count($rows) >= $limit && !is_int($cutoff)) {
            return [];
        }

        $events = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            try {
                $event = MercuryEvent::fromArray($row);
                if ($cutoff === null || $event->createdAt > $cutoff) {
                    $events[] = (object) $event->toArray();
                }
            } catch (\InvalidArgumentException $exception) {
                $this->logger->warning('Skipping an invalid Bookshelf event returned by Mercury.', ['exception' => $exception]);
            }
        }

        return $events;
    }
}
