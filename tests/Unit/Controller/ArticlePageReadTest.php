<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Reader\ArticleController;
use App\Dto\UserMetadata;
use App\Entity\Article;
use App\Enum\EventStatusEnum;
use App\Enum\KindsEnum;
use App\Repository\ArticleRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\HighlightService;
use App\Service\Nostr\NostrEventParser;
use App\Service\Nostr\NostrIdentityService;
use App\Service\Nostr\NostrNip19Service;
use App\Service\Reader\ArticleAccessService;
use App\Service\Reader\ArticlePageLoader;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\VanityNameService;
use App\Util\CommonMark\Converter;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use DecentNewsroom\NostrKernelBundle\Contract\Nip19\Nip19DecoderInterface;
use DecentNewsroom\NostrKernelBundle\Contract\Nip19\Nip19EncoderInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route as RouteAttribute;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;
use nostriphant\NIP19\Bech32;
use nostriphant\NIP19\Bits;
use nostriphant\NIP19\Checksum;

final class ArticlePageReadTest extends TestCase
{
    private const AUTHOR = '82341f882b6eabcd2ba7f1ef90aad961cf074af15b9ef44a09f9d2a8fbfbe6a2';

    public function testMissingArticleRendersLocalOnlyNotFound(): void
    {
        $repository = $this->createMock(ArticleRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->expects(self::never())->method('getMetadata');
        $metadata->expects(self::once())->method('withLocalMetadataOnly')
            ->willReturnCallback(static fn (callable $read): mixed => $read());
        $converter = $this->createMock(Converter::class);
        $converter->expects(self::never())->method('convertToHTML');
        $converter->expects(self::once())->method('withLocalRendering')
            ->willReturnCallback(static fn (callable $render): mixed => $render());
        $identity = new NostrIdentityService(
            $this->createMock(Nip19DecoderInterface::class),
            $this->createMock(Nip19EncoderInterface::class),
        );
        $policy = $this->createMock(ContentAuthorAccessPolicy::class);
        $loader = new ArticlePageLoader(
            $repository, $metadata, $converter, new NullLogger(), new NostrEventParser(),
            $identity, $this->createMock(UrlGeneratorInterface::class), new ArticleAccessService($identity),
            $this->createMock(HighlightService::class), $policy,
        );
        $controller = $this->controller($policy);

        $request = Request::create('/', server: ['HTTP_ACCEPT' => 'text/markdown']);
        $response = $controller->authorArticle($request, 'literal%2Fslug', $loader, new NullLogger(), $metadata, $converter, self::AUTHOR);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('pages/article_not_found.html.twig', $controller->view);
        self::assertTrue($controller->parameters['localOnly']);
        self::assertTrue($controller->parameters['translateMessage']);
        self::assertSame('reading_list_editor.article.not_found', $controller->parameters['message']);
        self::assertSame('literal%2Fslug', $controller->parameters['searchQuery']);
    }

    /** @dataProvider articleAcceptHeaders */
    public function testPublishedArticleNegotiatesMarkdown(array $accept, bool $expectsMarkdown): void
    {
        $title = "An article: about news\n---\nSecond line";
        $source = "## Article body\n\nText with **emphasis**.\n";
        $article = (new Article())->setPubkey(self::AUTHOR)->setSlug('example')->setKind(KindsEnum::LONGFORM)
            ->setEventStatus(EventStatusEnum::PUBLISHED)->setCreatedAt(new \DateTimeImmutable('2024-06-07T08:00:00Z'))
            ->setTitle($title)->setContent($source);
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::once())->method('findOneBy')->willReturn($article);
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->expects(self::once())->method('getMetadata')->with(self::AUTHOR, false)
            ->willReturn(new UserMetadata(name: 'A. Writer'));
        $metadata->expects($expectsMarkdown ? self::never() : self::once())->method('withLocalMetadataOnly')
            ->willReturnCallback(static fn (callable $read): mixed => $read());
        $converter = $this->createMock(Converter::class);
        $converter->expects($expectsMarkdown ? self::never() : self::exactly(2))->method('withLocalRendering')
            ->willReturnCallback(static fn (callable $render): mixed => $render());
        $converter->expects($expectsMarkdown ? self::never() : self::once())->method('convertToHTML')->willReturn('<p>HTML</p>');

        $nip19 = new NostrNip19Service();
        $address = $nip19->encodeAddr(self::AUTHOR, 'example', KindsEnum::LONGFORM->value);
        $encoder = $this->createMock(Nip19EncoderInterface::class);
        $encoder->expects($expectsMarkdown ? self::once() : self::never())->method('encode')->willReturn($address);
        $identity = new NostrIdentityService($this->createMock(Nip19DecoderInterface::class), $encoder);
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->expects(self::once())->method('generate')->with(
            'author-article-slug', ['npub' => self::AUTHOR, 'slug' => 'example'], UrlGeneratorInterface::ABSOLUTE_URL,
        )->willReturn('https://example.test/p/author/d/example');
        $policy = $this->createMock(ContentAuthorAccessPolicy::class);
        $loader = new ArticlePageLoader(
            $repository, $metadata, $converter, new NullLogger(), new NostrEventParser(),
            $identity, $urls, new ArticleAccessService($identity), $this->createMock(HighlightService::class), $policy,
        );
        $controller = $this->controller($policy);
        $request = Request::create('/');
        $request->headers->set('Accept', $accept);

        $response = $controller->authorArticle($request, 'example', $loader, new NullLogger(), $metadata, $converter, self::AUTHOR);

        self::assertSame(200, $response->getStatusCode());
        self::assertContains('Accept', $response->getVary());
        if (!$expectsMarkdown) {
            self::assertSame('pages/article.html.twig', $controller->view);
            self::assertSame('<p>HTML</p>', $controller->parameters['content']);

            return;
        }

        self::assertSame('', $controller->view);
        self::assertSame('text/markdown; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertStringStartsWith("---\n", $response->getContent());
        [$frontMatter, $body] = explode("\n---\n\n", substr($response->getContent(), 4), 2);
        self::assertSame([
            'title' => $title,
            'author' => 'A. Writer',
            'author_pubkey' => self::AUTHOR,
            'published' => '2024-06-07',
            'canonical' => 'https://example.test/p/author/d/example',
            'nostr' => $address,
        ], Yaml::parse($frontMatter));
        self::assertSame($source, $body);
    }

    public static function articleAcceptHeaders(): iterable
    {
        yield 'default HTML' => [[], false];
        yield 'wildcard HTML' => [['*/*'], false];
        yield 'HTML preferred' => [['text/html, text/markdown;q=0.8'], false];
        yield 'HTML tie' => [['text/markdown, text/html'], false];
        yield 'unacceptable Markdown' => [['text/markdown;q=0, */*;q=1'], false];
        yield 'higher wildcard quality' => [['text/markdown;q=0.5, */*;q=1'], false];
        yield 'Markdown' => [['text/markdown'], true];
        yield 'higher Markdown quality' => [['text/html;q=0.3, text/markdown;q=0.8'], true];
        yield 'charset, case, and repeated header fields' => [['TEXT/MARKDOWN;Charset="utf-8"', 'text/html;q=0.8'], true];
    }

    public function testMissingDraftIsLocalOnlyWithoutSearch(): void
    {
        $repository = $this->createMock(ArticleRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->method('withLocalMetadataOnly')->willReturnCallback(static fn (callable $read): mixed => $read());
        $converter = $this->createMock(Converter::class);
        $converter->method('withLocalRendering')->willReturnCallback(static fn (callable $render): mixed => $render());
        $identity = new NostrIdentityService(
            $this->createMock(Nip19DecoderInterface::class),
            $this->createMock(Nip19EncoderInterface::class),
        );
        $policy = $this->createMock(ContentAuthorAccessPolicy::class);
        $loader = new ArticlePageLoader(
            $repository, $metadata, $converter, new NullLogger(), new NostrEventParser(),
            $identity, $this->createMock(UrlGeneratorInterface::class), new ArticleAccessService($identity),
            $this->createMock(HighlightService::class), $policy,
        );
        $controller = $this->controller($policy, new InMemoryUser(self::AUTHOR, null));
        $controller->authorDraft('', $loader, $metadata, $converter, self::AUTHOR);
        self::assertSame('pages/article_not_found.html.twig', $controller->view);
        self::assertTrue($controller->parameters['localOnly']);
        self::assertStringNotContainsString('SearchComponent', $this->renderMissingTemplate($controller->parameters));
    }

    public function testMissingDisambiguationIsLocalOnlyWithoutSearch(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())->method('findBy')->willReturn([]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->with(Article::class)->willReturn($repository);
        $controller = $this->controller($this->createMock(ContentAuthorAccessPolicy::class));
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->expects(self::once())->method('withLocalMetadataOnly')->willReturnCallback(static fn (callable $read): mixed => $read());
        $converter = $this->createMock(Converter::class);
        $converter->expects(self::once())->method('withLocalRendering')->willReturnCallback(static fn (callable $render): mixed => $render());
        $controller->disambiguation('missing', $entityManager, $metadata, $converter);
        self::assertTrue($controller->parameters['localOnly']);
        self::assertTrue($controller->parameters['translateMessage']);
        self::assertStringNotContainsString('SearchComponent', $this->renderMissingTemplate($controller->parameters));
    }

    public function testMissingVanityProfileIsLocalOnlyWithoutSearch(): void
    {
        $controller = $this->controller($this->createMock(ContentAuthorAccessPolicy::class));
        [$metadata, $converter] = $this->localServices();
        $method = new \ReflectionMethod(ArticleController::class, 'resolveVanityOrRedirect');
        $method->invoke($controller, null, 'missing', 'author-vanity-article-slug', ['slug' => 'a'], $metadata, $converter);
        self::assertTrue($controller->parameters['localOnly']);
        self::assertStringNotContainsString('SearchComponent', $this->renderMissingTemplate($controller->parameters));
    }

    public function testMissingShortDraftRouteIsLocalOnlyWithoutSearch(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getRepository')->with(Article::class)->willReturn($repository);
        $controller = $this->controller($this->createMock(ContentAuthorAccessPolicy::class), new InMemoryUser(self::AUTHOR, null));
        [$metadata, $converter] = $this->localServices();
        $controller->draftSlug('missing', $manager, $metadata, $converter);
        self::assertTrue($controller->parameters['localOnly']);
        self::assertStringNotContainsString('SearchComponent', $this->renderMissingTemplate($controller->parameters));
    }

    public function testLocalMissingTemplateDoesNotClaimSearchOrActivateComponent(): void
    {
        $html = $this->renderMissingTemplate([
            'message' => 'reading_list_editor.article.not_found',
            'translateMessage' => true,
            'localOnly' => true,
            'searchQuery' => 'missing',
        ]);
        self::assertStringContainsString('Article not found locally', $html);
        self::assertStringNotContainsString('article.trySearching', $html);
        self::assertStringNotContainsString('SearchComponent', $html);
        self::assertStringNotContainsString('event-fetch', $html);
    }

    /** @dataProvider articleKinds */
    public function testLegacyAddressRedirectsToTheLocalArticleRoute(int $kind, string $route): void
    {
        $nip19 = new NostrNip19Service();
        $controller = $this->controller($this->createMock(ContentAuthorAccessPolicy::class));
        $controller->naddr($nip19->encodeAddr(self::AUTHOR, 'literal%2Fslug:part', $kind), $nip19);

        self::assertSame($route, $controller->route);
        self::assertSame([
            'npub' => $nip19->encodeNpub(self::AUTHOR),
            'slug' => 'literal%2Fslug:part',
        ], $controller->routeParameters);
    }

    public static function articleKinds(): iterable
    {
        yield 'published' => [30023, 'author-article-slug'];
        yield 'draft' => [30024, 'author-draft-slug'];
    }

    /** @dataProvider emptyArticleKinds */
    public function testEmptyNaddrUsesRoutableLocalPage(int $kind, string $route): void
    {
        $nip19 = new NostrNip19Service();
        $controller = $this->controller($this->createMock(ContentAuthorAccessPolicy::class));
        $controller->naddr($nip19->encodeAddr(self::AUTHOR, '', $kind), $nip19);
        self::assertSame($route, $controller->route);
        self::assertSame(['npub' => $nip19->encodeNpub(self::AUTHOR)], $controller->routeParameters);

        $routes = $this->routes();
        $context = new RequestContext();
        $url = (new UrlGenerator($routes, $context))->generate($route, $controller->routeParameters);
        $matched = (new UrlMatcher($routes, $context))->match($url);
        self::assertSame($route, $matched['_route']);
        self::assertSame('', $matched['slug']);
    }

    public static function emptyArticleKinds(): iterable
    {
        yield 'published' => [30023, 'author-article-empty'];
        yield 'draft' => [30024, 'author-draft-empty'];
    }

    /** @dataProvider invalidAddresses */
    public function testMalformedAddressIsRejectedBeforeSuppressionOrRedirect(string $address): void
    {
        $policy = $this->createMock(ContentAuthorAccessPolicy::class);
        $policy->expects(self::never())->method('assertReadable');
        $controller = $this->controller($policy);
        $this->expectException(NotFoundHttpException::class);
        $controller->naddr($address, new NostrNip19Service());
    }

    public static function invalidAddresses(): iterable
    {
        $author = Bech32::fromHexToBytes(self::AUTHOR);
        $kind = Bech32::fromIntegerToBytes(30023);
        yield 'bad checksum' => ['naddr1invalid'];
        yield 'missing identifier TLV' => [self::encodeTlv([2, 32, ...$author, 3, 4, ...$kind])];
        yield 'missing author' => [self::encodeTlv([0, 0, 3, 4, ...$kind])];
        yield 'missing kind' => [self::encodeTlv([0, 0, 2, 32, ...$author])];
        yield 'short author' => [self::encodeTlv([0, 0, 2, 1, 1, 3, 4, ...$kind])];
        yield 'short kind' => [self::encodeTlv([0, 0, 2, 32, ...$author, 3, 2, 117, 71])];
        yield 'truncated value' => [self::encodeTlv([0, 0, 2, 32, ...$author, 3, 4, 0])];
        yield 'ambiguous identifiers' => [self::encodeTlv([0, 0, 0, 1, 65, 2, 32, ...$author, 3, 4, ...$kind])];
    }

    public function testEmptyFrameRoutesMatchExactEmptySlug(): void
    {
        $routes = $this->routes();
        $context = new RequestContext();
        $generator = new UrlGenerator($routes, $context);
        $matcher = new UrlMatcher($routes, $context);
        foreach (['aside', 'list-nav', 'comments', 'highlights', 'related'] as $name) {
            $route = 'article-empty-' . $name . '-frame';
            $match = $matcher->match($generator->generate($route, ['npub' => 'npub1test']));
            self::assertSame($route, $match['_route']);
            self::assertSame('', $match['slug']);
        }
    }

    private static function encodeTlv(array $bytes): string
    {
        $checksum = new Checksum('naddr', Bits::encode($bytes));
        return $checksum(static fn (string $encoded, int $word): string => $encoded . Bech32::BECH32_CHARSET[$word]);
    }

    private function routes(): RouteCollection
    {
        $routes = new RouteCollection();
        foreach ((new \ReflectionClass(ArticleController::class))->getMethods() as $method) {
            foreach ($method->getAttributes(RouteAttribute::class) as $attribute) {
                $definition = $attribute->newInstance();
                if (!str_contains((string) $definition->name, 'empty')) {
                    continue;
                }
                $routes->add($definition->name, new Route(
                    $definition->path,
                    $definition->defaults,
                    $definition->requirements,
                ));
            }
        }
        return $routes;
    }

    private function renderMissingTemplate(array $parameters): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/templates/pages/article_not_found.html.twig');
        $twig = new Environment(new ArrayLoader([
            'article' => $source,
            'layout.html.twig' => '{% block title %}{% endblock %}{% block body %}{% endblock %}',
        ]));
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string =>
            $key === 'reading_list_editor.article.not_found' ? 'Article not found locally' : $key));
        $twig->addFunction(new TwigFunction('path', static fn (string $route): string => '/' . $route));
        return $twig->render('article', $parameters);
    }

    private function localServices(): array
    {
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->expects(self::once())->method('withLocalMetadataOnly')->willReturnCallback(static fn (callable $read): mixed => $read());
        $converter = $this->createMock(Converter::class);
        $converter->expects(self::once())->method('withLocalRendering')->willReturnCallback(static fn (callable $render): mixed => $render());
        return [$metadata, $converter];
    }

    private function controller(ContentAuthorAccessPolicy $policy, ?UserInterface $viewer = null): ArticleController
    {
        return new class($this->createMock(VanityNameService::class), $policy, $viewer) extends ArticleController {
            public function __construct(VanityNameService $vanity, ContentAuthorAccessPolicy $policy, private ?UserInterface $viewer)
            {
                parent::__construct($vanity, $policy);
            }
            public string $view = '';
            public array $parameters = [];
            public string $route = '';
            public array $routeParameters = [];

            public function render(string $view, array $parameters = [], ?Response $response = null): Response
            {
                $this->view = $view;
                $this->parameters = $parameters;
                return $response ?? new Response();
            }

            protected function getUser(): ?UserInterface
            {
                return $this->viewer;
            }

            protected function redirectToRoute(string $route, array $parameters = [], int $status = 302): RedirectResponse
            {
                $this->route = $route;
                $this->routeParameters = $parameters;
                return new RedirectResponse('/', $status);
            }
        };
    }
}
