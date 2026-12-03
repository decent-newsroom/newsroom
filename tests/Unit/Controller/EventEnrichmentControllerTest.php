<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Api\EventEnrichmentController;
use App\Service\BrowserEventEnrichment;
use App\Service\DispatchThrottle;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenStorage\TokenStorageInterface;

final class EventEnrichmentControllerTest extends TestCase
{
    private CsrfTokenManager $csrf;
    private BrowserEventEnrichment $service;
    private DispatchThrottle $throttle;
    private EventEnrichmentController $controller;
    private string $token;

    protected function setUp(): void
    {
        $storage = new class implements TokenStorageInterface {
            private array $tokens = [];
            public function getToken(string $tokenId): string { return $this->tokens[$tokenId]; }
            public function setToken(string $tokenId, string $token): void { $this->tokens[$tokenId] = $token; }
            public function removeToken(string $tokenId): ?string { $token = $this->tokens[$tokenId] ?? null; unset($this->tokens[$tokenId]); return $token; }
            public function hasToken(string $tokenId): bool { return isset($this->tokens[$tokenId]); }
        };
        $this->csrf = new CsrfTokenManager(storage: $storage, namespace: '');
        $this->token = $this->csrf->getToken('browser_event_enrichment')->getValue();
        $this->service = $this->createMock(BrowserEventEnrichment::class);
        $this->throttle = $this->createMock(DispatchThrottle::class);
        $this->throttle->method('acquire')->willReturn(true);
        $this->controller = new EventEnrichmentController($this->service, $this->csrf, $this->throttle);
    }

    public function testAnonymousValidCsrfProcessesEachBatchItem(): void
    {
        $this->service->expects(self::exactly(2))->method('enrich')->willReturn(['id' => null, 'status' => 'invalid']);
        $response = $this->controller->enrich($this->request('{"events":[{},{}]}'));
        self::assertSame(200, $response->getStatusCode());
        self::assertCount(2, json_decode($response->getContent(), true)['results']);
    }

    public function testCsrfMustMatchTokenId(): void
    {
        $this->service->expects(self::never())->method('enrich');
        self::assertSame(403, $this->controller->enrich($this->request('{"events":[{}]}', 'bad'))->getStatusCode());
        $wrong = $this->csrf->getToken('other')->getValue();
        self::assertSame(403, $this->controller->enrich($this->request('{"events":[{}]}', $wrong))->getStatusCode());
    }

    public function testRequestBoundsAndMalformedBatches(): void
    {
        $this->service->expects(self::never())->method('enrich');
        self::assertSame(413, $this->controller->enrich($this->request(str_repeat('x', EventEnrichmentController::MAX_BODY_BYTES + 1)))->getStatusCode());
        self::assertSame(413, $this->controller->enrich($this->request(json_encode(['events' => array_fill(0, 21, [])])))->getStatusCode());
        foreach (['{', '{"events":{}}', '{"events":{"0":{}}}', '{"events":[]}', '{}'] as $content) {
            self::assertSame(400, $this->controller->enrich($this->request($content))->getStatusCode());
        }
    }

    public function testRateLimitStopsProcessing(): void
    {
        $throttle = $this->createMock(DispatchThrottle::class);
        $throttle->method('acquire')->willReturn(false);
        $this->service->expects(self::never())->method('enrich');
        $controller = new EventEnrichmentController($this->service, $this->csrf, $throttle);
        self::assertSame(429, $controller->enrich($this->request('{"events":[{}]}'))->getStatusCode());
    }

    public function testRedisThrottleFailureIsLoggedAndAllowsBestEffortUpload(): void
    {
        $redis = $this->createMock(\Redis::class);
        $redis->method('set')->willThrowException(new \RedisException('unavailable'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            'Redis unavailable in DispatchThrottle, bypassing',
            self::callback(static fn (array $context): bool => $context['namespace'] === 'browser_event_enrichment'),
        );
        $this->service->expects(self::once())->method('enrich')->willReturn(['id' => null, 'status' => 'invalid']);
        $controller = new EventEnrichmentController($this->service, $this->csrf, new DispatchThrottle($redis, $logger));
        self::assertSame(200, $controller->enrich($this->request('{"events":[{}]}'))->getStatusCode());
    }

    private function request(string $body, ?string $token = null): Request
    {
        return Request::create('/api/events/enrich', 'POST', server: [
            'HTTP_X_CSRF_TOKEN' => $token ?? $this->token,
            'REMOTE_ADDR' => '127.0.0.1',
        ], content: $body);
    }
}
