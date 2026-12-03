<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Controller\Reader\RetiredRelayFeedController;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface;
use Symfony\Component\Routing\RequestContext;

final class RetiredRelayFeedRoutesTest extends KernelTestCase
{
    /** @dataProvider retiredPaths */
    public function testActualRouterSelectsDependencyFreeTombstone(string $path, string $method): void
    {
        self::bootKernel();
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RequestMatcherInterface::class, $router);
        $request = Request::create($path, $method);
        $router->setContext((new RequestContext())->fromRequest($request));
        $match = $router->matchRequest($request);

        self::assertSame(RetiredRelayFeedController::class, $match['_controller']);
        self::assertSame([], (new \ReflectionClass(RetiredRelayFeedController::class))->getConstructor()?->getParameters() ?? []);
        $response = (new RetiredRelayFeedController())();
        self::assertSame(410, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public static function retiredPaths(): iterable
    {
        yield 'index get' => ['/relay-feed', 'GET'];
        yield 'index post' => ['/relay-feed', 'POST'];
        yield 'trailing slash' => ['/relay-feed/', 'GET'];
        yield 'feed' => ['/relay-feed/0123456789abcdef', 'GET'];
        yield 'legacy keepalive get' => ['/relay-feed/0123456789abcdef/keepalive', 'GET'];
        yield 'legacy keepalive post' => ['/relay-feed/0123456789abcdef/keepalive', 'POST'];
        yield 'vanity tab collision' => ['/relay-feed/stream', 'GET'];
        yield 'trailing slash post' => ['/relay-feed/', 'POST'];
    }

    public function testUnrelatedVanityRouteStillMatches(): void
    {
        self::bootKernel();
        $router = self::getContainer()->get('router');
        $request = Request::create('/another-author', 'GET');
        $router->setContext((new RequestContext())->fromRequest($request));
        self::assertSame('author-vanity-profile', $router->matchRequest($request)['_route']);
    }

    public function testKernelReturnsGoneForLegacyRequests(): void
    {
        $kernel = self::bootKernel();
        foreach ([
            ['/relay-feed', 'GET'],
            ['/relay-feed/', 'GET'],
            ['/relay-feed/stream', 'GET'],
            ['/relay-feed/0123456789abcdef/keepalive', 'POST'],
        ] as [$path, $method]) {
            $response = $kernel->handle(Request::create($path, $method));
            self::assertSame(410, $response->getStatusCode(), $path);
            self::assertSame('', $response->getContent());
        }
    }
}
