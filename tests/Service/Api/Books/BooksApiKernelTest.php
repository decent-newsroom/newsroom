<?php

declare(strict_types=1);

namespace App\Tests\Service\Api\Books;

use App\BooksApiKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

final class BooksApiKernelTest extends TestCase
{
    public function testTheStandaloneKernelServesAndThrottlesTheExistingRoutes(): void
    {
        $directory = sys_get_temp_dir().'/books-api-kernel-test-'.bin2hex(random_bytes(8));
        $variables = [
            'BOOKS_API_RATE_LIMIT_DIR' => $directory,
            'BOOKS_API_RATE_LIMIT' => '1',
            'BOOKS_API_MCP_ANALYTICS_TOKEN' => '',
            'BOOKS_API_TRUSTED_PROXIES' => '10.0.0.2',
        ];
        $originalServer = array_intersect_key($_SERVER, $variables);
        $originalEnv = array_intersect_key($_ENV, $variables);
        $originalProxies = Request::getTrustedProxies();
        $originalHeaders = Request::getTrustedHeaderSet();
        $_SERVER = array_replace($_SERVER, $variables);
        $_ENV = array_replace($_ENV, $variables);
        $kernel = new BooksApiKernel('test', true);

        try {
            self::assertSame(200, $kernel->handle(Request::create('/healthz'))->getStatusCode());
            self::assertSame(404, $kernel->handle(Request::create('/bookshelf'))->getStatusCode());

            $preflight = $kernel->handle(Request::create('/books/api/events', 'OPTIONS'));
            self::assertSame(204, $preflight->getStatusCode());
            self::assertSame('*', $preflight->headers->get('Access-Control-Allow-Origin'));

            // Missing required query parameters exercise the controller without contacting Elasticsearch.
            $proxiedRequest = static fn (string $address): Request => Request::create('/books/api/events', server: [
                'REMOTE_ADDR' => '10.0.0.2',
                'HTTP_X_FORWARDED_FOR' => $address,
            ]);
            self::assertSame(400, $kernel->handle($proxiedRequest('192.0.2.1'))->getStatusCode());
            $limited = $kernel->handle($proxiedRequest('192.0.2.1'));
            if ($limited->getStatusCode() === 400) {
                // The minute may roll over between requests on a slow runner.
                $limited = $kernel->handle($proxiedRequest('192.0.2.1'));
            }
            self::assertSame(429, $limited->getStatusCode());
            self::assertGreaterThan(0, (int) $limited->headers->get('Retry-After'));
            self::assertSame('*', $limited->headers->get('Access-Control-Allow-Origin'));
            self::assertSame(400, $kernel->handle($proxiedRequest('192.0.2.2'))->getStatusCode());
        } finally {
            $kernel->shutdown();
            Request::setTrustedProxies($originalProxies, $originalHeaders);
            $_SERVER = array_replace(array_diff_key($_SERVER, $variables), $originalServer);
            $_ENV = array_replace(array_diff_key($_ENV, $variables), $originalEnv);
            (new Filesystem())->remove($directory);
        }
    }
}
