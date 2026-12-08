<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\AuthorController;
use App\Controller\Reader\ArticleController;
use App\Repository\ArticleRepository;
use App\Service\Nostr\NostrLinkParser;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\VanityNameService;
use nostriphant\NIP19\Bech32;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Routing\AttributeRouteControllerLoader;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Matcher\RedirectableUrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

final class AuthorProfileRoutingTest extends TestCase
{
    private const NPUB = 'npub1h6sntuq7ucvzhpsc4j42tmha2fclyt2u3v5zwsflaz22wgq9rsmqfl3tt5';

    public function testTrailingSlashRedirectsWithoutPassingSlashAsNpub(): void
    {
        $match = $this->matcher()->match('/p/' . self::NPUB . '/');

        self::assertSame('/p/' . self::NPUB, $match['_redirect_path']);
        self::assertSame('author-profile', $match['_route']);
        self::assertSame(self::NPUB, $match['npub']);
    }

    public function testCanonicalProfileMatchesWithoutRedirect(): void
    {
        $match = $this->matcher()->match('/p/' . self::NPUB);

        self::assertSame('author-profile', $match['_route']);
        self::assertSame(self::NPUB, $match['npub']);
        self::assertArrayNotHasKey('_redirect_path', $match);
    }

    /** @dataProvider tabs */
    public function testProfileTabsRemainCanonical(string $tab): void
    {
        $match = $this->matcher()->match('/p/' . self::NPUB . '/' . $tab);

        self::assertSame('author-profile-tab', $match['_route']);
        self::assertSame(self::NPUB, $match['npub']);
        self::assertSame($tab, $match['tab']);
    }

    /** @dataProvider tabs */
    public function testUntrustedNip05HintRedirectsToCanonicalTab(string $tab): void
    {
        $routes = $this->routes();
        $match = $this->matcher($routes)->match('/p/' . self::NPUB . '/wrong@example.invalid/' . $tab);
        self::assertSame(self::NPUB, $match['npub']);
        self::assertSame($tab, $match['tab']);
        self::assertNotSame('author-profile-tab', $match['_route']);

        $response = $this->invokeCompatibilityAction($routes, $match, '/p/' . self::NPUB . '/wrong@example.invalid/' . $tab);
        self::assertSame('/p/' . self::NPUB . '/' . $tab, $response->getTargetUrl());
    }

    /** @dataProvider trailingSlashOptions */
    public function testUntrustedNip05BaseRedirectsToCanonicalProfile(bool $trailingSlash): void
    {
        $routes = $this->routes();
        $base = '/p/' . self::NPUB . '/wrong@example.invalid';
        $match = $this->matcher($routes)->match($base . ($trailingSlash ? '/' : ''));

        self::assertNotSame('author-profile', $match['_route']);
        self::assertNotSame('author-profile-tab', $match['_route']);
        self::assertSame(self::NPUB, $match['npub']);
        self::assertSame('wrong@example.invalid', $match['nip05']);
        if ($trailingSlash) {
            self::assertSame($base, $match['_redirect_path']);
            $match = $this->matcher($routes)->match($match['_redirect_path']);
        } else {
            self::assertArrayNotHasKey('_redirect_path', $match);
        }

        $response = $this->invokeCompatibilityAction($routes, $match, $base);
        self::assertSame('/p/' . self::NPUB, $response->getTargetUrl());
    }

    public static function trailingSlashOptions(): iterable
    {
        yield 'without trailing slash' => [false];
        yield 'with trailing slash' => [true];
    }

    public function testInvalidChecksumReturnsNotFoundBeforePolicyOrVanityLookup(): void
    {
        $npub = substr(self::NPUB, 0, -1) . 'q';
        self::assertTrue(Bech32::isValidNPub(self::NPUB));
        self::assertFalse(Bech32::isValidNPub($npub));
        $match = $this->matcher()->match('/p/' . $npub);
        self::assertSame('author-profile', $match['_route']);
        self::assertSame($npub, $match['npub']);

        $policy = $this->createMock(ContentAuthorAccessPolicy::class);
        $policy->expects(self::never())->method('assertReadable');
        $vanity = $this->createMock(VanityNameService::class);
        $vanity->expects(self::never())->method('getActiveByNpub');
        $vanity->expects(self::never())->method('getActiveByVanityName');
        $logger = new NullLogger();
        $controller = new AuthorController(
            $logger,
            new NostrLinkParser($logger),
            $vanity,
            new ArrayAdapter(),
            $this->createMock(ArticleRepository::class),
            $policy,
        );

        $this->expectException(NotFoundHttpException::class);
        $controller->index($match['npub']);
    }

    private function invokeCompatibilityAction(RouteCollection $routes, array $match, string $path): RedirectResponse
    {
        [$class, $method] = explode('::', $match['_controller'], 2);
        self::assertSame(AuthorController::class, $class);
        $controller = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $container = new Container();
        $container->set('router', new UrlGenerator($routes, new RequestContext()));
        $controller->setContainer($container);

        $action = new \ReflectionMethod($class, $method);
        $arguments = [];
        foreach ($action->getParameters() as $parameter) {
            if (array_key_exists($parameter->getName(), $match)) {
                $arguments[] = $match[$parameter->getName()];
            } elseif ($parameter->getType() instanceof \ReflectionNamedType && $parameter->getType()->getName() === Request::class) {
                $arguments[] = Request::create($path);
            } elseif ($parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();
            } else {
                self::fail('Unexpected compatibility action dependency: ' . $parameter->getName());
            }
        }

        $response = $action->invokeArgs($controller, $arguments);
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertTrue($response->isRedirect());
        return $response;
    }

    public static function tabs(): iterable
    {
        foreach (['stream', 'overview', 'articles', 'media', 'highlights', 'drafts'] as $tab) {
            yield $tab => [$tab];
        }
    }

    /** @dataProvider malformedNpubs */
    public function testMalformedProfileIdentifiersAreNotMatched(string $npub): void
    {
        foreach (['', '/stream', '/wrong@example.invalid/stream', '/lists'] as $suffix) {
            try {
                $match = $this->matcher()->match('/p/' . $npub . $suffix);
                self::fail('Malformed npub matched ' . $match['_route'] . ' for suffix ' . $suffix);
            } catch (ResourceNotFoundException) {
                self::assertTrue(true);
            }
        }
    }

    public static function malformedNpubs(): iterable
    {
        yield 'too short' => ['npub1' . str_repeat('q', 57)];
        yield 'too long' => ['npub1' . str_repeat('q', 59)];
        yield 'wrong prefix' => ['npuq1' . str_repeat('q', 58)];
        yield 'uppercase prefix' => ['NPUB1' . str_repeat('q', 58)];
        foreach (['1', 'b', 'i', 'o', 'A', '-', '.'] as $character) {
            yield 'invalid character ' . $character => ['npub1' . str_repeat('q', 57) . $character];
        }
        yield 'slash inside' => ['npub1' . str_repeat('q', 30) . '/' . str_repeat('q', 28)];
        yield 'encoded slash inside' => ['npub1' . str_repeat('q', 30) . '%2F' . str_repeat('q', 28)];
    }

    public function testAllBech32AlphabetCharactersAreAcceptedByRouting(): void
    {
        $alphabet = '023456789acdefghjklmnpqrstuvwxyz';
        $npub = 'npub1' . $alphabet . substr($alphabet, 0, 26);
        $match = $this->matcher()->match('/p/' . $npub);

        self::assertSame('author-profile', $match['_route']);
        self::assertSame($npub, $match['npub']);
    }

    /** @dataProvider adjacentPaths */
    public function testAdjacentRoutesStillMatch(string $suffix, string $route): void
    {
        $match = $this->matcher()->match('/p/' . self::NPUB . $suffix);

        self::assertSame($route, $match['_route']);
        self::assertSame(self::NPUB, $match['npub']);
    }

    public static function adjacentPaths(): iterable
    {
        yield 'lists' => ['/lists', 'author-reading-lists'];
        yield 'individual list' => ['/list/example', 'reading-list'];
        yield 'article' => ['/d/example', 'author-article-slug'];
        yield 'article comments' => ['/d/example/comments', 'article-comments-frame'];
        yield 'empty article' => ['/d-empty', 'author-article-empty'];
        yield 'draft' => ['/d/example/draft', 'author-draft-slug'];
    }

    private function routes(): RouteCollection
    {
        $loader = new AttributeRouteControllerLoader();
        $routes = new RouteCollection();
        $routes->addCollection($loader->load(AuthorController::class));
        $routes->addCollection($loader->load(ArticleController::class));

        return $routes;
    }

    private function matcher(?RouteCollection $routes = null): RedirectableUrlMatcher
    {
        return new class($routes ?? $this->routes(), new RequestContext()) extends RedirectableUrlMatcher {
            public function redirect(string $path, string $route, ?string $scheme = null): array
            {
                return ['_redirect_path' => $path];
            }
        };
    }
}
