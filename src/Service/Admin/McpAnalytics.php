<?php

declare(strict_types=1);

namespace App\Service\Admin;

use Psr\Log\LoggerInterface;

class McpAnalytics
{
    public const OPERATIONS = [
        'search_articles', 'get_article', 'list_latest', 'list_by_author',
        'list_by_topic', 'list_topics', 'search_books', 'get_book', 'search_book_sections',
    ];

    public const BOOK_ROUTES = [
        'books_api_publications_search' => 'search_books',
        'books_api_event_show' => 'get_book',
        'books_api_publication_sections_search' => 'search_book_sections',
        'books_api_events_query' => 'query_events',
        'books_api_events_filter' => 'filter_events',
        'books_api_publications_recommendations' => 'recommend_books',
    ];

    private const OTHER_BOOKS = 'books_api:';
    private const PREFIX = 'mcp_analytics:v1:';
    private const RECORD = <<<'LUA'
        redis.call('HINCRBY', KEYS[1], ARGV[1] .. ':requests', 1)
        redis.call('HINCRBY', KEYS[1], ARGV[1] .. ':errors', ARGV[2])
        redis.call('HINCRBY', KEYS[1], ARGV[1] .. ':duration_us', ARGV[3])
        redis.call('EXPIRE', KEYS[1], 691200)
        return 1
        LUA;

    public function __construct(
        private readonly \Redis $redis,
        private readonly LoggerInterface $logger,
    ) {}

    public function record(string $operation, int $status, int $durationUs): void
    {
        if (!in_array($operation, self::OPERATIONS, true)) {
            throw new \InvalidArgumentException('Unknown MCP analytics operation.');
        }

        $this->increment($operation, $status, $durationUs);
    }

    public function recordOtherBookRequest(string $operation, int $status, int $durationUs): void
    {
        if (!in_array($operation, self::BOOK_ROUTES, true)) {
            throw new \InvalidArgumentException('Unknown Books API operation.');
        }

        $this->increment(self::OTHER_BOOKS . $operation, $status, $durationUs);
    }

    private function increment(string $operation, int $status, int $durationUs): void
    {
        try {
            $date = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            if ($this->redis->eval(self::RECORD, [
                self::PREFIX . $date->format('Y-m-d'), $operation,
                $status >= 400 ? 1 : 0, max(0, $durationUs),
            ], 1) !== 1) {
                throw new \RuntimeException('MCP analytics write failed.');
            }
        } catch (\RedisException | \RuntimeException $e) {
            $this->logger->error('Failed to record MCP analytics', ['exception' => $e]);
        }
    }

    /**
     * @return array{error: true}|array{
     *     requests: int, errors: int, average_ms: ?float,
     *     daily: list<array{day: string, requests: int, errors: int, average_ms: ?float}>,
     *     operations: list<array{operation: string, requests: int, errors: int, average_ms: float}>,
     *     books: list<array{operation: string, requests: int, mcp: int, other: int, errors: int, average_ms: float}>
     * }
     */
    public function snapshot(): array
    {
        try {
            $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
            $daily = [];
            /** @var array<string, array{requests: int, errors: int, duration_us: int}> $totals */
            $totals = array_fill_keys(self::OPERATIONS, ['requests' => 0, 'errors' => 0, 'duration_us' => 0]);
            $otherBooks = array_fill_keys(self::BOOK_ROUTES, ['requests' => 0, 'errors' => 0, 'duration_us' => 0]);
            for ($day = 0; $day < 7; ++$day) {
                $date = $today->modify("-$day days")->format('Y-m-d');
                $data = $this->redis->hGetAll(self::PREFIX . $date);
                if ($data === false) {
                    throw new \RuntimeException('MCP analytics read failed.');
                }
                $dayTotals = ['requests' => 0, 'errors' => 0, 'duration_us' => 0];
                foreach (self::OPERATIONS as $operation) {
                    foreach (array_keys($dayTotals) as $field) {
                        $value = (int) ($data[$operation . ':' . $field] ?? 0);
                        $totals[$operation][$field] += $value;
                        $dayTotals[$field] += $value;
                    }
                }
                foreach (self::BOOK_ROUTES as $operation) {
                    foreach (array_keys($dayTotals) as $field) {
                        $otherBooks[$operation][$field] += (int) ($data[self::OTHER_BOOKS . $operation . ':' . $field] ?? 0);
                    }
                }
                $daily[] = [
                    'day' => $date,
                    'requests' => $dayTotals['requests'],
                    'errors' => $dayTotals['errors'],
                    'average_ms' => $dayTotals['requests'] > 0 ? $dayTotals['duration_us'] / $dayTotals['requests'] / 1000.0 : null,
                ];
            }

            $requests = array_sum(array_column($totals, 'requests'));
            $duration = array_sum(array_column($totals, 'duration_us'));
            $operations = [];
            foreach ($totals as $operation => $metrics) {
                if ($metrics['requests'] > 0) {
                    $operations[] = [
                        'operation' => $operation,
                        'requests' => $metrics['requests'],
                        'errors' => $metrics['errors'],
                        'average_ms' => $metrics['duration_us'] / $metrics['requests'] / 1000.0,
                    ];
                }
            }
            usort($operations, static fn (array $a, array $b): int => $b['requests'] <=> $a['requests']);

            // An attributed request already has an MCP counter. Include it once in the Books breakdown.
            $books = [];
            foreach ($otherBooks as $operation => $other) {
                $mcp = $totals[$operation] ?? [];
                $count = $other['requests'] + ($mcp['requests'] ?? 0);
                if ($count > 0) {
                    $books[] = [
                        'operation' => $operation,
                        'requests' => $count,
                        'mcp' => $mcp['requests'] ?? 0,
                        'other' => $other['requests'],
                        'errors' => $other['errors'] + ($mcp['errors'] ?? 0),
                        'average_ms' => ($other['duration_us'] + ($mcp['duration_us'] ?? 0)) / $count / 1000.0,
                    ];
                }
            }

            return [
                'requests' => $requests,
                'errors' => array_sum(array_column($totals, 'errors')),
                'average_ms' => $requests > 0 ? $duration / $requests / 1000.0 : null,
                'operations' => $operations,
                'books' => $books,
                'daily' => array_reverse($daily),
            ];
        } catch (\RedisException | \RuntimeException $e) {
            $this->logger->error('Failed to read MCP analytics', ['exception' => $e]);

            return ['error' => true];
        }
    }
}
