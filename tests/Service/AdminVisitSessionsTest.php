<?php

declare(strict_types=1);

namespace AppTests\Service;

use App\Repository\VisitRepository;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class AdminVisitSessionsTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get('doctrine')->getConnection();
        $this->connection->executeStatement(<<<'SQL'
            CREATE TEMPORARY TABLE visit (
                id BIGSERIAL PRIMARY KEY,
                route VARCHAR(255) NOT NULL,
                visited_at TIMESTAMP NOT NULL,
                session_id VARCHAR(255),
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

    public function testRecentSessionsAndPageCountsExcludeUtilityTraffic(): void
    {
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO visit (route, visited_at, session_id, is_bot) VALUES
                ('/topics', CURRENT_DATE, 'one', FALSE),
                ('/search', CURRENT_DATE, 'one', FALSE),
                ('/search', CURRENT_DATE, 'two', FALSE),
                ('/api/search', CURRENT_DATE, 'three', FALSE),
                ('/internal/api', CURRENT_DATE, 'three', FALSE),
                ('/books/api/test', CURRENT_DATE, 'three', FALSE),
                ('/admin', CURRENT_DATE, 'three', FALSE),
                ('/zap/invoice-generated', CURRENT_DATE, NULL, FALSE),
                ('/p/npub/d/story/comments', CURRENT_DATE, 'three', FALSE),
                ('/home/stream', CURRENT_DATE, 'three', FALSE),
                ('/mag/science/chapters-frame', CURRENT_DATE, 'three', FALSE),
                ('/topics', CURRENT_DATE, 'four', TRUE),
                ('/topics', CURRENT_DATE - INTERVAL '8 days', 'five', FALSE)
            SQL);

        /** @var VisitRepository $repository */
        $repository = self::getContainer()->get(VisitRepository::class);
        $since = new \DateTimeImmutable('-7 days');
        self::assertSame(3, $repository->countVisitsSince($since));
        self::assertSame(3, (int) $repository->getVisitsPerDay(7)[0]['count']);

        $sessions = $repository->getRecentSessionsFromSample($since);
        self::assertCount(1, $sessions);
        self::assertSame('one', $sessions[0]['sessionId']);
        self::assertSame(2, (int) $sessions[0]['visitCount']);
    }
}
