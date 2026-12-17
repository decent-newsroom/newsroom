<?php

declare(strict_types=1);

namespace App\Controller\Administration;

use App\Repository\VisitRepository;
use App\Service\Admin\AdminDashboardService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
class VisitorAnalyticsFrameController extends AbstractController
{
    #[Route('/admin/analytics/visits', name: 'admin_analytics_visits_graph')]
    public function visitsGraph(): Response
    {
        return $this->render('admin/analytics_visits_graph.html.twig');
    }

    #[Route('/admin/analytics/visits/daily', name: 'admin_analytics_visits_graph_frame')]
    public function visitsGraphFrame(AdminDashboardService $analytics): Response
    {
        $snapshot = $analytics->getVisitStats();
        return $this->render('admin/analytics_frames/visits_graph.html.twig', [
            'dailyVisits' => $snapshot['daily'] ?? null,
            'snapshot' => $snapshot,
        ]);
    }

    #[Route('/admin/analytics/bot/frame/{report}', name: 'admin_analytics_bot_frame', requirements: ['report' => 'summary|daily|agents'])]
    public function botFrame(string $report, VisitRepository $visits, AdminDashboardService $analytics): Response
    {
        $data = $analytics->getVisitReport('bot.' . $report, fn () => match ($report) {
            'summary' => $visits->getBotVsHumanStats(),
            'daily' => $visits->getBotVisitsPerDay(14),
            'agents' => $visits->getTopBotUserAgents(20, new \DateTimeImmutable('-7 days')),
        });

        return $this->render('admin/analytics_frames/bot.html.twig', [
            'report' => $report,
            'data' => $data,
        ]);
    }

    #[Route('/admin/analytics/subdomains/frame/{report}', name: 'admin_analytics_subdomains_frame', requirements: ['report' => 'visits24|visits7|unique7|domains|daily|routes'])]
    public function subdomainFrame(string $report, VisitRepository $visits, AdminDashboardService $analytics): Response
    {
        if (in_array($report, ['domains', 'daily'], true)) {
            $data = $analytics->getVisitReport('subdomain.' . $report, fn () => $report === 'domains'
                ? $visits->getSubdomainVisitCounts(new \DateTimeImmutable('-30 days'))
                : $visits->getSubdomainVisitsPerDay(30));
        } else {
            $snapshot = $analytics->getVisitStats();
            $periods = $snapshot['periods'] ?? [];
            $data = match ($report) {
                'visits24' => $periods['24h']['subdomain_visits'] ?? null,
                'visits7' => $periods['7d']['subdomain_visits'] ?? null,
                'unique7' => $periods['7d']['subdomain_visitors'] ?? null,
                'routes' => $periods['7d']['subdomain_routes'] ?? null,
            };
        }

        return $this->render('admin/analytics_frames/subdomain.html.twig', [
            'snapshot' => $snapshot ?? null,
            'report' => $report,
            'data' => $data,
        ]);
    }
}
