<?php

declare(strict_types=1);

namespace AppTests\Service;

use App\Repository\VisitRepository;
use App\Service\Analytics\VisitSnapshotBuilder;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class AdminVisitSnapshotTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get('doctrine')->getConnection();
        $this->connection->executeStatement(<<<'SQL'
            CREATE TEMPORARY TABLE visit (
                id BIGSERIAL PRIMARY KEY,
                visited_at TIMESTAMP NOT NULL,
                route VARCHAR(255) NOT NULL,
                subdomain VARCHAR(255) DEFAULT NULL,
                session_id VARCHAR(255) DEFAULT NULL,
                referer VARCHAR(2048) DEFAULT NULL,
                is_bot BOOLEAN NOT NULL DEFAULT FALSE
            ) ON COMMIT PRESERVE ROWS
            SQL);
        $this->connection->executeStatement('CREATE INDEX ON visit (visited_at, id)');
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS pg_temp.visit');
        self::ensureKernelShutdown();
        parent::tearDown();
    }

    public function testOverviewCountsVisitorsBotsAndPagesForEachWindow(): void
    {
        $now = new \DateTimeImmutable('2026-12-03 12:00:00');
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO visit (visited_at, route, subdomain, session_id, referer, is_bot)
            VALUES
                ('2026-12-03 11:00:00', '/topics', NULL, 'one', 'https://example.com', FALSE),
                ('2026-12-03 10:00:00', '/topics', NULL, 'one', NULL, FALSE),
                ('2026-12-03 09:00:00', '/topics', 'edition', 'two', '', FALSE),
                ('2026-12-03 08:00:00', '/search', NULL, NULL, NULL, FALSE),
                ('2026-12-03 07:00:00', '/api/example', NULL, 'bot', NULL, TRUE),
                ('2026-12-03 07:00:00', '/api/example', NULL, 'api', NULL, FALSE),
                ('2026-12-03 07:00:00', '/internal/api/test', NULL, 'internal', NULL, FALSE),
                ('2026-12-03 07:00:00', '/books/api/test', NULL, 'books-api', NULL, FALSE),
                ('2026-12-03 07:00:00', '/admin/analytics', NULL, 'admin', NULL, FALSE),
                ('2026-12-03 07:00:00', '/assets/app.js', NULL, 'asset', NULL, FALSE),
                ('2026-12-03 07:00:00', '/article-editor/preview/latest', NULL, 'partial', NULL, FALSE),
                ('2026-12-03 07:00:00', '/article-editor/recovery', NULL, 'recovery-list', NULL, FALSE),
                ('2026-12-03 07:00:00', '/article-editor/recovery/123e4567-e89b-12d3-a456-426614174000', NULL, 'recovery-write', NULL, FALSE),
                ('2026-12-02 12:00:00', '/topics', NULL, 'one', NULL, FALSE),
                ('2026-12-02 11:59:59', '/topics', NULL, 'three', NULL, FALSE),
                ('2026-11-26 12:00:00', '/topics', NULL, 'two', NULL, FALSE),
                ('2026-11-26 11:59:59', '/outside', NULL, 'old', NULL, TRUE),
                ('2026-12-03 12:00:01', '/future', NULL, 'future', NULL, TRUE)
            SQL);

        $snapshot = $this->build($now);
        $periods = $snapshot['periods'];

        self::assertSame([
            'visits' => 5, 'unique_sessions' => 2, 'referred_visits' => 1, 'bot_requests' => 1,
            'top_routes' => [
                ['route' => '/topics', 'subdomain' => null, 'count' => 3, 'visitors' => 1],
                ['route' => '/search', 'subdomain' => null, 'count' => 1, 'visitors' => 0],
                ['route' => '/topics', 'subdomain' => 'edition', 'count' => 1, 'visitors' => 1],
            ], 'subdomain_visits' => 1, 'subdomain_visitors' => 1,
            'subdomain_routes' => [['route' => '/topics', 'subdomain' => 'edition', 'count' => 1]],
        ], $periods['24h']);
        self::assertSame(7, $periods['7d']['visits']);
        self::assertSame(3, $periods['7d']['unique_sessions']);
        self::assertSame(1, $periods['7d']['bot_requests']);
        self::assertSame(3, $periods['7d']['top_routes'][0]['visitors']);
    }

    private function build(\DateTimeImmutable $now, ?ArrayAdapter $cache = null): array
    {
        return (new VisitSnapshotBuilder(self::getContainer()->get(VisitRepository::class), $cache ?? new ArrayAdapter()))->build($now);
    }

    public function testOldestDaySurvivesMoreThanTwoHundredThousandRecentRequests(): void
    {
        $now = new \DateTimeImmutable('2026-12-03 12:00:00');
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO visit (visited_at, route, is_bot)
            SELECT '2026-12-01 12:00:00', '/older', true FROM generate_series(1, :limit)
            SQL, ['limit' => 200001]);
        $this->connection->executeStatement("INSERT INTO visit (visited_at, route) VALUES ('2026-12-03 10:00:00', '/recent'), ('2026-11-26 13:15:00', '/oldest')");

        $snapshot = $this->build($now);
        $periods = $snapshot['periods'];

        self::assertSame(1, $periods['24h']['visits']);
        self::assertSame(200001, $periods['7d']['bot_requests']);
        self::assertSame(2, $periods['7d']['visits']);
        self::assertSame(['day' => '2026-11-26', 'count' => 1, 'bots' => 0], $snapshot['daily'][0]);
        self::assertCount(7, $snapshot['daily']);
    }

    public function testWarmRefreshReusesClosedHoursAndMovesBothWindowEdges(): void
    {
        $pool = new ArrayAdapter();
        $now = new \DateTimeImmutable('2026-12-03 12:15:00');
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO visit (visited_at, route, session_id) VALUES
                ('2026-11-26 12:15:00', '/oldest', 'one'),
                ('2026-12-02 12:15:00', '/yesterday', 'one'),
                ('2026-12-03 08:15:00', '/cached', 'one')
            SQL);
        $first = $this->build($now, $pool);
        self::assertSame(2, $first['periods']['24h']['visits']);
        self::assertSame(3, $first['periods']['7d']['visits']);
        // Simulate a source change to prove the closed hour was not read again.
        $this->connection->executeStatement("DELETE FROM pg_temp.visit WHERE route = '/cached'");
        $this->connection->executeStatement("INSERT INTO visit (visited_at, route, session_id) VALUES ('2026-12-03 12:19:00', '/fresh', 'one')");
        $next = $this->build($now->modify('+5 minutes'), $pool);
        self::assertSame(['/cached', '/fresh'], array_column($next['periods']['24h']['top_routes'], 'route'));
        self::assertSame(3, $next['periods']['7d']['visits']);
        self::assertSame(1, $next['periods']['7d']['unique_sessions']);
        self::assertSame(1, $next['daily'][0]['count']);
    }

    public function testEmptyOverviewAndQueryTimeoutRecovery(): void
    {
        $repository = self::getContainer()->get(VisitRepository::class);
        $timeoutBefore = $this->connection->fetchOne('SHOW statement_timeout');
        try {
            $repository->runAdminReport(fn () => $this->connection->executeQuery('SELECT pg_sleep(1)'), 20);
            self::fail('Expected PostgreSQL to cancel the report.');
        } catch (\Doctrine\DBAL\Exception\DriverException $e) {
            self::assertSame('57014', $e->getSQLState());
        }
        self::assertSame($timeoutBefore, $this->connection->fetchOne('SHOW statement_timeout'));

        foreach ($this->build(new \DateTimeImmutable())['periods'] as $period) {
            self::assertSame([
                'visits' => 0, 'unique_sessions' => 0, 'referred_visits' => 0, 'bot_requests' => 0,
                'top_routes' => [], 'subdomain_visits' => 0, 'subdomain_visitors' => 0, 'subdomain_routes' => [],
            ], $period);
        }
    }
}
