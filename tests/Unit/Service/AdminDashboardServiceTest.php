<?php

declare(strict_types=1);

namespace AppTests\Unit\Service;

use App\Repository\VisitRepository;
use App\Service\Admin\AdminDashboardService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class AdminDashboardServiceTest extends TestCase
{
    public function testColdOverviewDoesNotQueryPostgres(): void
    {
        $visits = $this->createMock(VisitRepository::class);
        $visits->expects(self::never())->method('runAdminReport');
        $visits->expects(self::never())->method('getAdminSnapshot');
        $service = new AdminDashboardService($visits, new ArrayAdapter(), new ArrayAdapter(), new NullLogger());

        self::assertSame(['pending' => true], $service->getVisitStats());
    }

    public function testFailedRefreshKeepsPreviousSnapshot(): void
    {
        $periods = ['24h' => ['visits' => 12], '7d' => ['visits' => 29]];
        $visits = $this->createMock(VisitRepository::class);
        $visits->expects(self::exactly(2))->method('runAdminReport')
            ->with(self::callback('is_callable'), 20000)->willReturnCallback(static fn (callable $query) => $query());
        $visits->expects(self::exactly(2))->method('getAdminSnapshot')->willReturnOnConsecutiveCalls(
            $periods,
            $this->throwException(new \RuntimeException('PostgreSQL unavailable')),
        );
        $service = new AdminDashboardService($visits, new ArrayAdapter(), new ArrayAdapter(), new NullLogger());
        $service->refreshVisitStats();
        $snapshot = $service->getVisitStats();
        self::assertSame($periods, $snapshot['periods']);
        self::assertFalse($snapshot['stale']);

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
        $service = new AdminDashboardService($visits, new ArrayAdapter(), new ArrayAdapter(), new NullLogger());
        $failedQuery = static fn () => throw new \RuntimeException('timed out');

        self::assertSame(0, $service->getVisitReport('visits', static fn () => 0));
        self::assertSame(0, $service->getVisitReport('visits', $failedQuery));
        self::assertNull($service->getVisitReport('route_lookup', $failedQuery, cache: false));
    }
}
