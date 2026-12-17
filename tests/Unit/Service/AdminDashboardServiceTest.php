<?php

declare(strict_types=1);

namespace AppTests\Unit\Service;

use App\Command\RefreshVisitAnalyticsCommand;
use App\Repository\VisitRepository;
use App\Service\Admin\AdminDashboardService;
use App\Service\Analytics\VisitSnapshotBuilder;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Tester\CommandTester;

class AdminDashboardServiceTest extends TestCase
{
    private function service(VisitRepository $visits): AdminDashboardService
    {
        $pool = new ArrayAdapter();

        return new AdminDashboardService($visits, $pool, new ArrayAdapter(), new NullLogger(), new VisitSnapshotBuilder($visits, $pool));
    }

    public function testColdOverviewDoesNotQueryPostgres(): void
    {
        $visits = $this->createMock(VisitRepository::class);
        $visits->expects(self::never())->method('runAdminReport');
        $visits->expects(self::never())->method('getVisitSlice');
        $service = $this->service($visits);

        self::assertSame(['pending' => true], $service->getVisitStats());
    }

    public function testConcurrentRefreshSkipsWork(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('fetchOne')
            ->with(self::stringContains('pg_try_advisory_lock'))->willReturn(false);
        $analytics = $this->createMock(AdminDashboardService::class);
        $analytics->expects(self::never())->method('refreshVisitStats');
        $command = new CommandTester(new RefreshVisitAnalyticsCommand($analytics, $connection));
        self::assertSame(0, $command->execute([]));
    }

    public function testFailedRefreshKeepsPreviousSnapshot(): void
    {
        $visits = $this->createMock(VisitRepository::class);
        $visits->method('runAdminReport')->with(self::callback('is_callable'), 5000)
            ->willReturnCallback(static fn (callable $query) => $query());
        $offline = false;
        $visits->method('getVisitSlice')->willReturnCallback(static function () use (&$offline) {
            if ($offline) {
                throw new \RuntimeException('PostgreSQL unavailable');
            }

            return [['page' => '/', 'visitor' => 'same', 'domain' => null, 'referred' => false]];
        });
        $service = $this->service($visits);
        $service->refreshVisitStats();
        $snapshot = $service->getVisitStats();
        self::assertSame(1, $snapshot['periods']['7d']['unique_sessions']);
        self::assertFalse($snapshot['stale']);

        $offline = true;
        try {
            $service->refreshVisitStats();
            self::fail('Expected the refresh to report a failure.');
        } catch (\RuntimeException $e) {
            self::assertSame('PostgreSQL unavailable', $e->getMessage());
        }
        self::assertEquals($snapshot, $service->getVisitStats());
    }

    public function testEmptyAndUnavailableReportsHaveDifferentResults(): void
    {
        $visits = $this->createMock(VisitRepository::class);
        $visits->expects(self::exactly(2))->method('runAdminReport')
            ->with(self::callback('is_callable'), 1500)->willReturnCallback(static fn (callable $query) => $query());
        $service = $this->service($visits);
        $failedQuery = static fn () => throw new \RuntimeException('timed out');

        self::assertSame(0, $service->getVisitReport('visits', static fn () => 0));
        self::assertSame(0, $service->getVisitReport('visits', $failedQuery));
        self::assertNull($service->getVisitReport('route_lookup', $failedQuery, cache: false));
    }
}
