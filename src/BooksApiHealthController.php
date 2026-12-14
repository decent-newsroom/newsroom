<?php

declare(strict_types=1);

namespace App;

use App\Api\Books\Elasticsearch\BooksIndex;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class BooksApiHealthController
{
    public function liveness(): JsonResponse
    {
        return new JsonResponse(['status' => 'ok'], headers: ['Cache-Control' => 'no-store']);
    }

    public function readiness(BooksIndex $index): JsonResponse
    {
        if (!$index->isAvailable()) {
            return new JsonResponse(
                ['status' => 'unavailable'],
                Response::HTTP_SERVICE_UNAVAILABLE,
                ['Cache-Control' => 'no-store'],
            );
        }

        return $this->liveness();
    }
}
