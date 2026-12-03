<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Repository\VisitRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

class AdminDashboardService
{
    private const SNAPSHOT_CACHE_KEY = 'admin_visit_snapshot_v2';

    public function __construct(
        private readonly VisitRepository $visitRepository,
        #[Autowire(service: 'analytics.cache')]
        private readonly CacheItemPoolInterface $snapshotCache,
        private readonly CacheInterface $reportCache,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function getVisitStats(): array
    {
        try {
            $item = $this->snapshotCache->getItem(self::SNAPSHOT_CACHE_KEY);
            if (!$item->isHit()) {
                return ['pending' => true];
            }

            $snapshot = $item->get();
            $snapshot['stale'] = time() - $snapshot['generated_at']->getTimestamp() > 900;

            return $snapshot;
        } catch (\Exception $e) {
            $this->logger->error('Failed to get admin visit snapshot', ['exception' => $e]);

            // An unavailable snapshot must not be presented as zero traffic.
            return ['error' => true];
        }
    }

    public function refreshVisitStats(): void
    {
        $now = new \DateTimeImmutable();
        $periods = $this->visitRepository->runAdminReport(fn () => $this->visitRepository->getAdminSnapshot($now), 20000);
        $item = $this->snapshotCache->getItem(self::SNAPSHOT_CACHE_KEY);
        $item->set(['generated_at' => $now, 'periods' => $periods])->expiresAfter(604800);
        if (!$this->snapshotCache->save($item)) {
            throw new \RuntimeException('Failed to store visitor analytics in Redis.');
        }
    }

    public function getVisitReport(string $report, callable $query, bool $cache = true): mixed
    {
        $load = function (?ItemInterface $item = null) use ($report, $query): mixed {
            try {
                $item?->expiresAfter(300);

                return $this->visitRepository->runAdminReport($query, 1500);
            } catch (\Exception $e) {
                $item?->expiresAfter(30);
                $this->logger->warning('Failed to load visitor analytics report', ['report' => $report, 'exception' => $e]);

                return null;
            }
        };

        return $cache ? $this->reportCache->get('admin_visit_report_v1.' . $report, $load, 0) : $load();
    }
}
