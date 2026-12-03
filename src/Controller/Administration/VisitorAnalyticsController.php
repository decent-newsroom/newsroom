<?php

declare(strict_types=1);

namespace App\Controller\Administration;

use App\Repository\VisitRepository;
use App\Service\Admin\AdminDashboardService;
use App\Service\Admin\McpAnalytics;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
class VisitorAnalyticsController extends AbstractController
{
    #[Route('/admin/analytics', name: 'admin_analytics', methods: ['GET'])]
    public function index(Request $request, AdminDashboardService $analytics): Response
    {
        return $this->render('admin/analytics.html.twig', [
            'snapshot' => $analytics->getVisitStats(),
            'period' => $request->query->getString('period') === '24h' ? '24h' : '7d',
        ]);
    }

    #[Route('/admin/analytics/mcp', name: 'admin_analytics_mcp', methods: ['GET'])]
    public function mcpAnalytics(McpAnalytics $analytics): Response
    {
        return $this->render('admin/analytics_mcp.html.twig', ['snapshot' => $analytics->snapshot()]);
    }

    #[Route('/admin/analytics/detail', name: 'admin_analytics_detail')]
    public function detailAnalytics(): Response
    {
        return $this->render('admin/analytics_detail.html.twig');
    }

    #[Route('/admin/analytics/detail/{metric}', name: 'admin_analytics_detail_metric', requirements: ['metric' => 'visits|visitors|average|bounce|sessions'])]
    public function detailMetric(string $metric, VisitRepository $visits, AdminDashboardService $analytics): Response
    {
        $value = $analytics->getVisitReport('detail.' . $metric, fn () => $metric === 'sessions'
            ? $visits->getRecentSessionsFromSample(new \DateTimeImmutable('-7 days'))
            : $visits->getAdminDetailSampleMetric($metric, new \DateTimeImmutable('-30 days')));

        return $this->render('admin/analytics/_detail_metric.html.twig', [
            'metric' => $metric,
            'value' => $value,
        ]);
    }

    #[Route('/admin/analytics/bot', name: 'admin_analytics_bot')]
    public function botAnalytics(): Response
    {
        return $this->render('admin/analytics_bot.html.twig');
    }

    #[Route('/admin/analytics/subdomains', name: 'admin_analytics_subdomains')]
    public function subdomainAnalytics(): Response
    {
        return $this->render('admin/analytics_subdomains.html.twig');
    }
}
