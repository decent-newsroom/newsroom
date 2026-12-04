<?php

declare(strict_types=1);

namespace AppTests\Service;

use App\Repository\VisitRepository;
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

        $periods = self::getContainer()->get(VisitRepository::class)->getAdminSnapshot($now);

        self::assertSame([
            'visits' => 5, 'unique_sessions' => 2, 'referred_visits' => 1, 'bot_requests' => 1,
            'sampled_records' => 14, 'top_routes' => [
                ['route' => '/topics', 'subdomain' => null, 'count' => 3, 'visitors' => 1],
                ['route' => '/search', 'subdomain' => null, 'count' => 1, 'visitors' => 0],
                ['route' => '/topics', 'subdomain' => 'edition', 'count' => 1, 'visitors' => 1],
            ], 'capped' => false,
        ], $periods['24h']);
        self::assertSame(7, $periods['7d']['visits']);
        self::assertSame(3, $periods['7d']['unique_sessions']);
        self::assertSame(1, $periods['7d']['bot_requests']);
        self::assertSame(3, $periods['7d']['top_routes'][0]['visitors']);
    }

    public function testOverviewFlagsOnlyTheTruncatedWindow(): void
    {
        $now = new \DateTimeImmutable('2026-12-03 12:00:00');
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO visit (visited_at, route, is_bot)
            SELECT '2026-12-01 12:00:00', '/older', true FROM generate_series(1, :limit)
            SQL, ['limit' => VisitRepository::ADMIN_SNAPSHOT_LIMIT]);
        $this->connection->executeStatement("INSERT INTO visit (visited_at, route) VALUES ('2026-12-03 10:00:00', '/recent')");

        $periods = self::getContainer()->get(VisitRepository::class)->getAdminSnapshot($now);

        self::assertSame(1, $periods['24h']['visits']);
        self::assertFalse($periods['24h']['capped']);
        self::assertSame(VisitRepository::ADMIN_SNAPSHOT_LIMIT - 1, $periods['7d']['bot_requests']);
        self::assertTrue($periods['7d']['capped']);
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

        foreach ($repository->getAdminSnapshot(new \DateTimeImmutable()) as $period) {
            self::assertSame([
                'visits' => 0, 'unique_sessions' => 0, 'referred_visits' => 0, 'bot_requests' => 0,
                'sampled_records' => 0, 'top_routes' => [], 'capped' => false,
            ], $period);
        }
    }
}
