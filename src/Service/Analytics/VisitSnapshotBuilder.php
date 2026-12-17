<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Repository\VisitRepository;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Cron only. Combine completed hours once, newest first, for both rolling periods. */
final readonly class VisitSnapshotBuilder
{
    private const HOUR_KEY = 'admin_visit_hour_v1.';
    private const DIGEST_BYTES = 32;

    public function __construct(
        private VisitRepository $visits,
        #[Autowire(service: 'analytics.cache')]
        private CacheItemPoolInterface $cache,
    ) {
    }

    public function build(\DateTimeImmutable $now): array
    {
        $today = $now->setTime(0, 0);
        $day = $now->modify('-24 hours');
        $week = $now->modify('-7 days');
        // The database stores whole seconds. Include the snapshot second exactly once.
        $before = $now->modify('+1 second');
        $views = $bots = $referred = $hostedViews = 0;
        $counts = $identifiers = $visitors = $daily = $periods = [];

        foreach (['24h' => $day, '7d' => $week, 'calendar' => $week->setTime(0, 0)] as $period => $since) {
            while ($before > $since) {
                $last = $before->modify('-1 second');
                $hour = $last->setTime((int) $last->format('H'), 0);
                $from = max($hour, $since);
                // Leave a grace period for in-flight visit inserts. Never cache partial hours.
                $cacheable = $from == $hour && $before == $hour->modify('+1 hour')
                    && $before <= $now->modify('-10 minutes');
                $slice = $this->slice($from, $before, $cacheable);
                $before = $from;

                if ($from < $today) {
                    $date = $from->format('Y-m-d');
                    $daily[$date] ??= ['day' => $date, 'count' => 0, 'bots' => 0];
                    $daily[$date]['count'] += $slice['views'];
                    $daily[$date]['bots'] += $slice['bots'];
                }
                if ($period === 'calendar') {
                    continue;
                }
                $views += $slice['views'];
                $bots += $slice['bots'];
                $referred += $slice['referred'];
                foreach ($slice['pages'] as $page => [$count, $ids]) {
                    $hosted = $page[0] !== "\0";
                    $counts[$page] = ($counts[$page] ?? 0) + $count;
                    $identifiers[$page] ??= '';
                    $identifiers[$page] .= $ids;
                    if ($hosted) {
                        $hostedViews += $count;
                    }
                    // A visitor can appear on many pages and days, and on both types of host.
                    foreach (str_split($ids, self::DIGEST_BYTES) as $id) {
                        $visitors[$id] = $hosted || ($visitors[$id] ?? false);
                    }
                }
            }
            if ($period === 'calendar') {
                break;
            }

            ksort($counts, SORT_STRING);
            arsort($counts, SORT_NUMERIC);
            $top = $hostedTop = [];
            foreach ($counts as $page => $count) {
                [$domain, $route] = explode("\0", $page, 2);
                $row = ['route' => $route, 'subdomain' => $domain === '' ? null : $domain, 'count' => $count];
                if (count($top) < 10) {
                    $ids = str_split($identifiers[$page], self::DIGEST_BYTES);
                    $top[] = $row + ['visitors' => count(array_count_values($ids))];
                }
                if ($domain !== '' && count($hostedTop) < 15) {
                    $hostedTop[] = $row;
                }
                if (count($top) === 10 && count($hostedTop) === 15) {
                    break;
                }
            }
            $periods[$period] = [
                'visits' => $views, 'unique_sessions' => count($visitors),
                'referred_visits' => $referred, 'bot_requests' => $bots,
                'top_routes' => $top, 'subdomain_visits' => $hostedViews,
                'subdomain_visitors' => array_sum($visitors), 'subdomain_routes' => $hostedTop,
            ];
        }

        return ['generated_at' => $now, 'periods' => $periods, 'daily' => array_reverse(array_values($daily))];
    }

    private function slice(\DateTimeImmutable $from, \DateTimeImmutable $before, bool $cacheable): array
    {
        $item = $cacheable ? $this->cache->getItem(self::HOUR_KEY . $from->format('YmdH')) : null;
        if ($item?->isHit()) {
            return $item->get();
        }

        $slice = $this->visits->runAdminReport(function () use ($from, $before): array {
            $views = $bots = $referred = 0;
            $pages = [];
            foreach ($this->visits->getVisitSlice($from, $before) as $row) {
                if ($row['page'] === null) {
                    ++$bots;
                    continue;
                }
                ++$views;
                $referred += (int) $row['referred'];
                // PostgreSQL text cannot contain NUL. Keep the two host/path parts unambiguous.
                $page = $row['domain'] . "\0" . $row['page'];
                $pages[$page] ??= [0, ''];
                ++$pages[$page][0];
                if ($row['visitor'] !== null) {
                    // Fixed-width binary digests avoid storing raw cookie/session IDs in Redis.
                    $pages[$page][1] .= hash('sha256', $row['visitor'], true);
                }
            }

            return compact('views', 'bots', 'referred', 'pages');
        }, 5000);

        if ($item !== null && !$this->cache->save($item->set($slice)->expiresAfter(8 * 86400))) {
            throw new \RuntimeException('Failed to cache the visitor analytics hour.');
        }

        return $slice;
    }
}
