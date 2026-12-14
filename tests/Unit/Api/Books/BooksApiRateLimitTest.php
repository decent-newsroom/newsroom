<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Books;

use App\Api\Books\Http\BooksApiCorsSubscriber;
use App\Api\Books\Http\BooksApiRateLimiter;
use App\Api\Books\Http\BooksApiRateLimitSubscriber;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class BooksApiRateLimitTest extends TestCase
{
    private string $directory;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/books-api-test-'.bin2hex(random_bytes(8));
        $this->clock = new MockClock('2026-01-01 12:00:10 UTC');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testThePerClientBudgetsPersistAcrossInstancesAndResetEachMinute(): void
    {
        $limiter = $this->limiter();
        self::assertSame(0, $limiter->consume('2001:db8::1', true));

        $limiter = $this->limiter();
        self::assertSame(50, $limiter->consume('2001:0db8:0:0:0:0:0:1', true));
        self::assertSame(0, $limiter->consume('2001:db8::1', false));
        self::assertSame(50, $limiter->consume('2001:db8::1', false));
        self::assertSame(0, $limiter->consume('2001:db8::2', true));

        $this->clock->sleep(50);
        self::assertSame(0, $limiter->consume('2001:db8::1', true));
    }

    public function testPreflightIsExemptAndThrottledResponsesKeepCorsAndRetryAfter(): void
    {
        $subscriber = new BooksApiRateLimitSubscriber($this->limiter(), new NullLogger());
        $preflight = $this->request('books_api_options', 'OPTIONS');
        $subscriber->onRequest($preflight);
        self::assertNull($preflight->getResponse());

        $allowed = $this->request('books_api_publication_sections_search');
        $subscriber->onRequest($allowed);
        self::assertNull($allowed->getResponse());

        $limited = $this->request('books_api_publications_recommendations');
        $subscriber->onRequest($limited);
        $response = $limited->getResponse();
        self::assertNotNull($response);
        (new BooksApiCorsSubscriber())->onResponse(new ResponseEvent(
            $limited->getKernel(),
            $limited->getRequest(),
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        ));

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('50', $response->headers->get('Retry-After'));
        self::assertSame('Retry-After', $response->headers->get('Access-Control-Expose-Headers'));
        self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $basic = $this->request('books_api_events_filter');
        $subscriber->onRequest($basic);
        self::assertNull($basic->getResponse());
    }

    public function testStorageFailureStopsTheRequestBeforeItReachesTheController(): void
    {
        file_put_contents($this->directory, 'Not a directory');
        $subscriber = new BooksApiRateLimitSubscriber($this->limiter(), new NullLogger());
        $event = $this->request('books_api_publication_sections_search');
        $subscriber->onRequest($event);

        self::assertSame(503, $event->getResponse()?->getStatusCode());
    }

    private function limiter(): BooksApiRateLimiter
    {
        return new BooksApiRateLimiter($this->clock, $this->directory, 2, 1);
    }

    private function request(string $route, string $method = 'POST'): RequestEvent
    {
        $request = Request::create('/books/api/publications/sections/search', $method, server: ['REMOTE_ADDR' => '192.0.2.1']);
        $request->attributes->set('_route', $route);

        return new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
