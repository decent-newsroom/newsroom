<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Api\ArticleFetchController;
use PHPUnit\Framework\TestCase;

final class ArticleFetchControllerTest extends TestCase
{
    public function testLegacyActionHasNoFetchDependencies(): void
    {
        $controller = new \ReflectionClass(ArticleFetchController::class);
        self::assertNull($controller->getConstructor());
        self::assertSame(0, $controller->getMethod('fetchArticle')->getNumberOfParameters());

        $response = (new ArticleFetchController())->fetchArticle();
        self::assertSame(410, $response->getStatusCode());
        self::assertSame(
            ['success' => false, 'error' => 'Article fetching is unavailable'],
            json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR),
        );
    }
}
