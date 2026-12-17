<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

class AdminVisitSnapshotTemplateTest extends TestCase
{
    public function testReportPagesWaitForAClickBeforeLoadingQueries(): void
    {
        $twig = new Environment(new ChainLoader([
            new ArrayLoader(['layout.html.twig' => '{% block body %}{% endblock %}']),
            new FilesystemLoader(__DIR__ . '/../../templates'),
        ]));
        $twig->addFilter(new TwigFilter('trans', static fn (string $key) => $key));
        $twig->addFunction(new TwigFunction('path', static fn (string $route) => $route));
        $twig->addFunction(new TwigFunction('asset', static fn (string $path) => $path));

        $twig->addFilter(new TwigFilter('format_datetime', static fn () => ''));
        foreach (['analytics' => 1, 'analytics_bot' => 3, 'analytics_subdomains' => 6] as $page => $reports) {
            $html = $twig->render("admin/{$page}.html.twig", ['snapshot' => ['pending' => true], 'period' => '7d']);
            self::assertStringNotContainsString(' src=', $html);
            self::assertSame($reports, substr_count($html, 'data-turbo-prefetch="false"'));
        }
    }

    public function testSnapshotRendersNonzeroMetricsFromTheSharedPartial(): void
    {
        $html = $this->renderSnapshot([
            'periods' => ['7d' => [
                'visits' => 123, 'unique_sessions' => 45, 'referred_visits' => 6,
                'bot_requests' => 8, 'top_routes' => [],
            ]],
            'generated_at' => new \DateTimeImmutable(), 'stale' => false,
            'daily' => [['day' => '2026-12-01', 'count' => 10, 'bots' => 5]],
        ]);

        self::assertStringContainsString('class="metric-value">123</div>', $html);
        self::assertStringContainsString('class="metric-value">45</div>', $html);
        self::assertStringContainsString('class="metric-value">6</div>', $html);
        self::assertStringContainsString('2026-12-01', $html);
        self::assertStringNotContainsString('admin_snapshot.unavailable', $html);
    }

    public function testUnavailableSnapshotRendersNoticeWithoutFakeZeroMetrics(): void
    {
        $html = $this->renderSnapshot(['error' => true]);

        self::assertStringContainsString('admin_snapshot.unavailable', $html);
        self::assertStringNotContainsString('metric-grid', $html);
        self::assertStringNotContainsString('class="metric-value">0</div>', $html);
    }

    private function renderSnapshot(array $snapshot): string
    {
        $twig = new Environment(new FilesystemLoader(__DIR__ . '/../../templates'));
        $twig->addFilter(new TwigFilter('trans', static function (string $key): string {
            return $key;
        }));

        $twig->addFilter(new TwigFilter('format_datetime', static fn (\DateTimeInterface $date) => $date->format('c')));

        return $twig->render('admin/_visit_snapshot.html.twig', ['snapshot' => $snapshot, 'period' => '7d']);
    }
}
