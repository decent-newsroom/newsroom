<?php

declare(strict_types=1);

namespace App\Controller\Api;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api')]
final class ArticleFetchController
{
    /**
     * The legacy request carries no authoritative source occurrence or pin.
     * Keep the route for stale clients, but never perform or schedule a fetch.
     */
    #[Route('/fetch-article', name: 'api_fetch_article', methods: ['POST'])]
    public function fetchArticle(): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'error' => 'Article fetching is unavailable',
        ], 410);
    }
}
