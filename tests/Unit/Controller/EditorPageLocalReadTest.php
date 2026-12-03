<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Editor\EditorController;
use App\Entity\Article;
use App\Entity\User;
use App\Enum\KindsEnum;
use App\Repository\UserRelayListRepository;
use App\Service\Nostr\NostrEventParser;
use App\Service\Nostr\NostrRelayPool;
use App\Service\Nostr\RelayRegistry;
use App\Service\Nostr\UserRelayListService;
use App\Service\ProfileUpdateDispatcher;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class EditorPageLocalReadTest extends TestCase
{
    private const OWNER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const OTHER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** @dataProvider pageCases */
    public function testPagesUseLocalDataWithoutRelayAcquisition(string $page, bool $hasStoredRelays, bool $cacheHit): void
    {
        $user = new User();
        $user->setNpub(PublicKey::fromHex(self::OWNER)->toBech32());
        $user->setRelays($hasStoredRelays
            ? ['read' => [], 'write' => ['wss://example.test'], 'all' => ['wss://example.test'], 'created_at' => null]
            : null);
        $published = $this->article('published', KindsEnum::LONGFORM, self::OWNER);
        $draft = $this->article('draft', KindsEnum::LONGFORM_DRAFT, self::OWNER);
        $other = $this->article('other', KindsEnum::LONGFORM, self::OTHER);
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findBy')->willReturnCallback(static function (array $criteria) use ($published, $draft): array {
            if (isset($criteria['slug'])) {
                if ($criteria['kind'] === KindsEnum::LONGFORM_DRAFT) {
                    self::assertSame(self::OWNER, $criteria['pubkey']);
                }
                return $criteria['kind'] === KindsEnum::LONGFORM_DRAFT ? [$draft] : [$published];
            }
            self::assertSame(self::OWNER, $criteria['pubkey']);
            return $criteria['kind'] === KindsEnum::LONGFORM_DRAFT ? [$draft] : [$published];
        });
        $repository->method('findOneBy')->willReturnCallback(static function (array $criteria) use ($other): Article {
            self::assertSame(self::OTHER, $criteria['pubkey']);
            self::assertSame(KindsEnum::LONGFORM, $criteria['kind']);
            return $other;
        });
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->with(Article::class)->willReturn($repository);
        $em->expects(self::never())->method('flush');
        $em->expects(self::never())->method('persist');
        $storedRelays = $user->getRelays();
        $controller = $this->controller($user);
        $request = Request::create('/article-editor');
        $request->attributes->set('_route', $page === 'draft' ? 'editor-edit-slug-draft' : 'editor-create');
        $parser = $this->createMock(NostrEventParser::class);
        $relays = $this->relayService($em, $cacheHit);

        if ($page === 'preview') {
            $controller->previewArticle(PublicKey::fromHex(self::OTHER)->toBech32(), 'other', $em, $parser, $request, $relays);
            self::assertSame($other, $controller->parameters['article']);
        } else {
            $controller->newArticle($request, $em, $parser, $relays, match ($page) {
                'edit' => 'published',
                'draft' => 'draft',
                default => null,
            });
            self::assertSame(self::OWNER, $controller->parameters['article']->getPubkey());
        }

        self::assertSame([$published], $controller->parameters['recentArticles']);
        self::assertSame([$draft], $controller->parameters['drafts']);
        self::assertInstanceOf(FormView::class, $controller->parameters['form']);
        self::assertSame($storedRelays, $user->getRelays());
        self::assertSame($hasStoredRelays ? ['wss://example.test'] : [], $controller->parameters['displayRelays']['write']);
    }

    public static function pageCases(): iterable
    {
        foreach (['create', 'edit', 'draft', 'preview'] as $page) {
            foreach ([true, false] as $hasStoredRelays) {
                foreach ([true, false] as $cacheHit) {
                    yield sprintf('%s stored=%d cache=%d', $page, $hasStoredRelays, $cacheHit) => [$page, $hasStoredRelays, $cacheHit];
                }
            }
        }
    }

    public function testPageActionsHaveNoMessageDispatchDependencies(): void
    {
        foreach (['newArticle', 'previewArticle'] as $method) {
            foreach ((new \ReflectionMethod(EditorController::class, $method))->getParameters() as $parameter) {
                $type = $parameter->getType();
                $name = $type instanceof \ReflectionNamedType ? $type->getName() : '';
                self::assertNotContains($name, [MessageBusInterface::class, ProfileUpdateDispatcher::class]);
            }
        }
    }

    public function testAnonymousCreateKeepsLocalEditorAvailable(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('getRepository');
        $em->expects(self::never())->method('flush');
        $request = Request::create('/article-editor/create');
        $request->attributes->set('_route', 'editor-create');
        $controller = $this->controller(null);
        $controller->newArticle($request, $em, $this->createMock(NostrEventParser::class), $this->relayService($em));
        self::assertNull($controller->parameters['article']->getPubkey());
        self::assertSame([], $controller->parameters['recentArticles']);
        self::assertSame([], $controller->parameters['drafts']);
    }

    public function testEditingStoredArticleDoesNotChangeMissingAuthor(): void
    {
        $user = new User();
        $user->setNpub(PublicKey::fromHex(self::OWNER)->toBech32());
        $article = (new Article())->setSlug('example')->setKind(KindsEnum::LONGFORM)->setCreatedAt(new \DateTimeImmutable());
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findBy')->willReturnCallback(static fn (array $criteria): array => isset($criteria['slug']) ? [$article] : []);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $em->expects(self::never())->method('flush');
        $request = Request::create('/article-editor/edit/example');
        $request->attributes->set('_route', 'editor-edit-slug');
        $controller = $this->controller($user);
        $controller->newArticle($request, $em, $this->createMock(NostrEventParser::class), $this->relayService($em), 'example');
        self::assertSame($article, $controller->parameters['article']);
        self::assertNull($article->getPubkey());
    }

    /** @dataProvider normalizationCases */
    public function testLocalRelayNormalizationAndSessionArePreserved(string $page, array $storedRelays): void
    {
        $user = new User();
        $user->setNpub(PublicKey::fromHex(self::OWNER)->toBech32());
        $user->setRelays($storedRelays);
        $article = $this->article('example', KindsEnum::LONGFORM, self::OTHER);
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findBy')->willReturn([]);
        $repository->method('findOneBy')->willReturn($article);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $em->expects(self::never())->method('flush');
        $em->expects(self::never())->method('persist');
        $request = Request::create('/article-editor/create');
        $request->attributes->set('_route', 'editor-create');
        $session = new Session(new MockArraySessionStorage());
        $session->set('nostr_sign_method', 'bunker');
        $request->setSession($session);
        $controller = $this->controller($user);
        $parser = $this->createMock(NostrEventParser::class);
        $relays = $this->relayService($em);
        if ($page === 'preview') {
            $controller->previewArticle(PublicKey::fromHex(self::OTHER)->toBech32(), 'example', $em, $parser, $request, $relays);
        } else {
            $controller->newArticle($request, $em, $parser, $relays);
        }
        self::assertSame($storedRelays, $user->getRelays());
        self::assertSame(['wss://relay.example.test', 'wss://write.example.test'], $controller->parameters['displayRelays']['write']);
        self::assertSame('bunker', $session->get('nostr_sign_method'));

        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'));
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));
        $twig->addFunction(new TwigFunction('is_granted', static fn (): bool => false));
        $twig->addFunction(new TwigFunction('form_widget', static fn (): string => ''));
        $twig->addFunction(new TwigFunction('form_label', static fn (): string => ''));
        $html = $twig->render('editor/panels/_relays.html.twig', [
            'app' => (object) ['user' => $user],
            'displayRelays' => $controller->parameters['displayRelays'],
            'relay_registry' => (object) ['publicUrl' => 'wss://default.example.test'],
        ]);
        self::assertStringContainsString('wss://relay.example.test', $html);
        self::assertStringContainsString('wss://write.example.test', $html);
        self::assertStringNotContainsString('ws://strfry:7777', $html);
    }

    public static function normalizationCases(): iterable
    {
        foreach (['create', 'preview'] as $page) {
            yield "$page structured" => [$page, [
                'write' => ['ws://strfry:7777', 'wss://write.example.test'],
                'all' => ['ws://strfry:7777', 'wss://write.example.test'],
            ]];
            yield "$page flat" => [$page, ['ws://strfry:7777', 'wss://write.example.test']];
        }
    }

    public function testDraftLookupIsRestrictedToSignedInOwner(): void
    {
        $owner = new User();
        $owner->setNpub(PublicKey::fromHex(self::OWNER)->toBech32());
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())->method('findBy')
            ->with(['slug' => 'shared', 'kind' => KindsEnum::LONGFORM_DRAFT, 'pubkey' => self::OWNER])
            ->willReturn([]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $request = Request::create('/article-editor/edit/shared/draft');
        $request->attributes->set('_route', 'editor-edit-slug-draft');
        $this->expectException(NotFoundHttpException::class);
        $this->controller($owner)->newArticle($request, $em, $this->createMock(NostrEventParser::class), $this->relayService($em), 'shared');
    }

    public function testAnonymousCannotOpenDraft(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::never())->method('findBy');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $request = Request::create('/article-editor/edit/shared/draft');
        $request->attributes->set('_route', 'editor-edit-slug-draft');
        $this->expectException(AccessDeniedException::class);
        $this->controller(null)->newArticle($request, $em, $this->createMock(NostrEventParser::class), $this->relayService($em), 'shared');
    }

    private function relayService(EntityManagerInterface $em, bool $cacheHit = false): UserRelayListService
    {
        $backingCache = new ArrayAdapter();
        $item = $backingCache->getItem('user_relay_list_' . self::OWNER);
        if ($cacheHit) {
            $item->set(['read' => [], 'write' => ['wss://cached.test'], 'all' => ['wss://cached.test'], 'created_at' => null]);
            $backingCache->save($item);
            $item = $backingCache->getItem('user_relay_list_' . self::OWNER);
        }
        self::assertSame($cacheHit, $item->isHit());
        $cache = $this->createMock(CacheItemPoolInterface::class);
        $cache->expects(self::never())->method('getItem')->willReturn($item);
        $lists = $this->createMock(UserRelayListRepository::class);
        $lists->expects(self::never())->method('findOneBy');
        $pool = $this->createMock(NostrRelayPool::class);
        $pool->expects(self::never())->method('getRelay');
        $registry = new RelayRegistry(new NullLogger(), 'ws://strfry:7777', projectRelays: ['wss://relay.example.test']);
        return new UserRelayListService($pool, $registry, $lists, $em, $cache, new NullLogger());
    }

    private function article(string $slug, KindsEnum $kind, string $owner): Article
    {
        return (new Article())->setSlug($slug)->setKind($kind)->setPubkey($owner)->setCreatedAt(new \DateTimeImmutable());
    }

    private function controller(?UserInterface $user): EditorController
    {
        $form = $this->createMock(FormInterface::class);
        $form->method('createView')->willReturn(new FormView());
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $profiles = $this->createMock(ProfileUpdateDispatcher::class);
        $profiles->expects(self::never())->method('dispatch');
        $container = new Container();
        $container->set('messenger.default_bus', $bus);
        $container->set(MessageBusInterface::class, $bus);
        $container->set(ProfileUpdateDispatcher::class, $profiles);
        $controller = new class($user, $form) extends EditorController {
            public array $parameters = [];
            public function __construct(private ?UserInterface $user, private FormInterface $form) {}
            protected function getUser(): ?UserInterface { return $this->user; }
            protected function generateUrl(string $route, array $parameters = [], int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): string { return '/editor'; }
            protected function createForm(string $type, mixed $data = null, array $options = []): FormInterface { return $this->form; }
            protected function render(string $view, array $parameters = [], ?Response $response = null): Response {
                $this->parameters = $parameters;
                return new Response();
            }
        };
        $controller->setContainer($container);
        return $controller;
    }
}
