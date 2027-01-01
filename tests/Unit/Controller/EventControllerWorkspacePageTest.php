<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\EventController;
use App\Controller\Reader\ArticleController;
use App\Dto\EventWorkspace\EventPresentation;
use App\Entity\Article;
use App\Entity\Event;
use App\Entity\Highlight;
use App\Enum\KindsEnum;
use App\Repository\DeletedEventRepository;
use App\Repository\ArticleRepository;
use App\Repository\EventRepository;
use App\Repository\HighlightRepository;
use App\Repository\HiddenCoordinateRepository;
use App\Service\ArticleEventProjector;
use App\Service\Cache\RedisCacheService;
use App\Service\EventWorkspace\EventPresentationFactory;
use App\Service\EventWorkspace\EventPreviewAccessPolicy;
use App\Service\GenericEventProjector;
use App\Service\Graph\RecordIdentityService;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrIdentityService;
use App\Service\Nostr\NostrKeyService;
use App\Service\Nostr\NostrLinkParser;
use App\Service\Nostr\NostrNip19Service;
use App\Service\Nostr\NostrSigner;
use App\Service\Nostr\UserRelayListService;
use App\Service\Reader\ArticleAccessService;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\Reader\HighlightPage;
use App\Service\Reader\HighlightSourceVisibility;
use App\Service\UserMuteListService;
use App\Tests\Unit\Support\HighlightSourceVisibilityFactory;
use DecentNewsroom\NostrKernelBundle\Contract\Nip19\Nip19DecoderInterface;
use DecentNewsroom\NostrKernelBundle\Contract\Nip19\Nip19EncoderInterface;
use Innis\Nostr\Core\Infrastructure\Adapter\Secp256k1SignatureAdapter;
use nostriphant\NIP19\Bech32;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Routing\AttributeRouteControllerLoader;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Security\Core\User\UserInterface;

final class EventControllerWorkspacePageTest extends TestCase
{
    use HighlightSourceVisibilityFactory;

    private const ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const AUTHOR = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const VIEWER = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    /** @dataProvider exactIdentifiers */
    public function testLocalNoteUsesAuthorizedSnapshotAndPrivateResponse(string $identifier): void
    {
        $tags = [
            ['title', 'First'],
            ['e', str_repeat('d', 64), '', 'mention'],
            ['e', str_repeat('d', 64), 'wss://relay.example', 'mention'],
            ['t', 'news'],
            ['a', '30023:' . self::AUTHOR . ':article'],
        ];
        [$controller, $response] = $this->request($this->event(1, $tags), $this->policy(), identifier: $identifier);

        self::assertSame('event/index.html.twig', $controller->view);
        $snapshot = $controller->parameters['eventPresentation'];
        self::assertInstanceOf(EventPresentation::class, $snapshot);
        self::assertSame('Full body with https://example.test/', $snapshot->textContent);
        self::assertSame($tags, $snapshot->getRawTags());
        self::assertCount(3, $snapshot->references);
        self::assertSame([1, 2, 4], array_map(static fn ($ref) => $ref->position, $snapshot->references));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    public static function exactIdentifiers(): iterable
    {
        yield 'note' => [(new NostrNip19Service())->encodeNote(self::ID)];
        yield 'nevent' => [(string) Bech32::nevent(id: self::ID, kind: 1)];
    }

    /** @dataProvider exactArticleReferences */
    public function testExactArticleUsesCanonicalRoute(string $reference, string $eventId, array $tags, ?string $slug): void
    {
        $event = $this->event(30023, $tags);
        $event->setId($eventId);
        $request = Request::create('/e/' . $reference);
        $routes = (new AttributeRouteControllerLoader())->load(EventController::class);
        $match = (new UrlMatcher($routes, new RequestContext()))->match($request->getPathInfo());
        self::assertSame('nevent', $match['_route']);
        [, $response] = $this->request($event, $this->policy(), identifier: $match['nevent'], request: $request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        $articleRoutes = (new AttributeRouteControllerLoader())->load(ArticleController::class);
        $target = (new UrlMatcher($articleRoutes, new RequestContext()))->match($response->getTargetUrl());
        self::assertSame($slug === null ? 'author-article-empty' : 'author-article-slug', $target['_route']);
        self::assertSame((new NostrNip19Service())->encodeNpub(self::AUTHOR), $target['npub']);
        self::assertSame($slug ?? '', $target['slug']);
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public static function exactArticleReferences(): iterable
    {
        yield 'reported note URL' => [
            'note1tpa8uzj45l4m6jgu36spmegjd2gwk384zxvsf4d49uxyzmvqm7xq6ux4up',
            '587a7e0a55a7ebbd491c8ea01de5126a90eb44f5119904d5b52f0c416d80df8c',
            [['d', 'first:slug'], ['d', 'ignored']], 'first:slug',
        ];
        $nevent = (string) Bech32::nevent(id: self::ID, relays: ['wss://hint.example'], author: self::VIEWER, kind: 1);
        yield 'misleading nevent hints' => [$nevent, self::ID, [['d', '  a/b  ']], '  a/b  '];
        yield 'explicit empty identifier' => [$nevent, self::ID, [['d', ''], ['d', 'ignored']], null];
        yield 'implicit empty identifier' => [$nevent, self::ID, [], null];
    }

    /** @dataProvider deniedArticles */
    public function testRestrictedExactArticleIsNeverRenderedOrRedirected(array $tags, string $reason, int $kind = 30023): void
    {
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->expects(self::never())->method('getMetadata');
        $this->expectException(NotFoundHttpException::class);
        $this->request($this->event($kind, $tags), $this->policy($reason), $metadata);
    }

    public static function deniedArticles(): iterable
    {
        yield 'draft' => [[['d', 'draft']], '', 30024];
        yield 'unprojected protected article' => [[['d', 'private'], ['-']], ''];
        yield 'scoped article' => [[['d', 'private'], ['h', 'group']], ''];
        yield 'sensitive article' => [[['d', 'private'], ['content-warning', 'warning']], ''];
        yield 'malformed first signed d' => [[['d'], ['d', 'public']], ''];
        yield 'hidden coordinate' => [[['d', 'hidden']], 'hidden'];
        yield 'muted author' => [[['d', 'muted']], 'muted'];
        yield 'tombstoned revision' => [[['d', 'deleted']], 'deleted'];
    }

    /** @dataProvider projectedArticleCases */
    public function testExactArticleChecksStoredProjection(bool $hasEvent, string $case): void
    {
        $signer = new NostrSigner(Secp256k1SignatureAdapter::create());
        $raw = $signer->signWithPrivateKey(30023, [['d', 'signed']], 'article', str_repeat('1', 64), 123)->toArray();
        $event = $this->event(30023, $raw['tags']);
        $event->setPubkey($raw['pubkey']);
        $event->setId($raw['id']);
        $article = (new Article())->setKind(30023)->setEventId($raw['id'])->setPubkey($raw['pubkey'])
            ->setCreatedAt(123)->setSlug('signed');
        if ($case === 'tampered') {
            $raw['content'] = 'changed after signing';
        }
        if ($case === 'wrong projection') {
            $article->setSlug('other');
        }
        $article->setRaw($raw);
        $rows = [$article];
        if (in_array($case, ['exclusive duplicate', 'authorized member'], true)) {
            $rows[] = (clone $article)->setEssayistExclusive(true);
        }
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::once())->method('findHighlightSourcesByEventIds')
            ->with([$raw['id']])->willReturn([$raw['id'] => $rows]);
        if (!in_array($case, ['readable', 'authorized member'], true)) {
            $this->expectException(NotFoundHttpException::class);
        }
        [, $response] = $this->request(
            $event, $this->policy($case), articles: $articles, eventStored: $hasEvent, articleVerifier: new NostrEventVerifier($signer),
        );
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/p/' . (new NostrNip19Service())->encodeNpub($raw['pubkey']) . '/d/signed', $response->getTargetUrl());
    }

    public static function projectedArticleCases(): iterable
    {
        foreach ([true, false] as $hasEvent) {
            foreach (['readable', 'wrong projection', 'exclusive duplicate', 'authorized member'] as $case) {
                yield [$hasEvent, $case];
            }
        }
        yield 'projection-only signature mismatch' => [false, 'tampered'];
    }

    /** @dataProvider specialistAddresses */
    public function testSpecialistAddressesRedirectBeforeEventLookup(int $kind, string $route): void
    {
        $controller = new class($this->createMock(ArticleEventProjector::class), $this->createMock(ContentAuthorAccessPolicy::class)) extends EventController {
            public function redirectToRoute(string $route, array $parameters = [], int $status = 302): RedirectResponse
            {
                return new RedirectResponse('/' . $route, $status);
            }
        };
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::never())->method('findByNaddr');
        $logger = new NullLogger();
        $response = $controller->index(
            (new NostrNip19Service())->encodeAddr(self::AUTHOR, 'slug', $kind),
            new Request(), $this->createMock(RedisCacheService::class), new NostrLinkParser($logger),
            $logger, $repository, $this->createMock(MessageBusInterface::class),
            $this->createMock(NostrClient::class), $this->createMock(GenericEventProjector::class),
            $this->createMock(UserRelayListService::class),
        );
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/' . $route, $response->getTargetUrl());
    }

    public static function specialistAddresses(): iterable
    {
        yield 'longform' => [30023, 'author-article-slug'];
        yield 'chapter' => [30041, 'chapter'];
    }

    /** @dataProvider deniedPolicies */
    public function testLocalNoteDenialStopsBeforeMetadata(string $reason): void
    {
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->expects(self::never())->method('getMetadata');
        $this->expectException(NotFoundHttpException::class);
        $this->request($this->event(1, []), $this->policy($reason), $metadata);
    }

    public static function deniedPolicies(): iterable
    {
        yield 'tombstone' => ['deleted'];
        yield 'mute' => ['muted'];
        yield 'mute lookup failure' => ['failure'];
    }

    public function testMissingPreviewServicesDoNotFallBackToAnUncheckedPreview(): void
    {
        $controller = new EventController(
            $this->createMock(ArticleEventProjector::class),
            $this->createMock(ContentAuthorAccessPolicy::class),
        );
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findById')->willReturn($this->event(1, []));
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->expects(self::never())->method('getMetadata');
        $logger = new NullLogger();
        $this->expectException(\LogicException::class);
        $controller->index(
            (new NostrNip19Service())->encodeNote(self::ID), new Request(), $metadata,
            new NostrLinkParser($logger), $logger, $repository,
            $this->createMock(MessageBusInterface::class), $this->createMock(NostrClient::class),
            $this->createMock(GenericEventProjector::class), $this->createMock(UserRelayListService::class),
        );
    }

    public function testHighlightPagePreservesOnlyValidLowercaseNip84EventSourcesAndDisablesSharedCache(): void
    {
        $exactId = str_repeat('d', 64);
        $target = $this->event(KindsEnum::TEXT_NOTE->value, []);
        $target->setId($exactId);
        $sources = $this->createMock(EventRepository::class);
        $sources->expects(self::once())->method('findHighlightSourceTargets')
            ->with([], [$exactId])->willReturn(['eventIds' => [$exactId => $target], 'coordinates' => []]);
        [$controller, $response] = $this->request($this->event(KindsEnum::HIGHLIGHTS->value, [
            ['E', str_repeat('e', 64)],
            ['e', strtoupper($exactId), 'wss://relay.example', 'mention'],
            ['a', '30023:' . self::AUTHOR . ':article'],
        ]), $this->policy(), highlightSources: $this->highlightSources($sources, false));

        self::assertSame('pages/highlight.html.twig', $controller->view);
        self::assertSame($exactId, $controller->parameters['source']['event_ref']);
        self::assertTrue($controller->parameters['interactive']);
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    public function testDiscussionFrameRechecksSourceAccessBeforeRendering(): void
    {
        $frameRequest = Request::create('/?discussion=1');
        $frameRequest->headers->set('Turbo-Frame', 'event-discussion');
        $sourceId = str_repeat('d', 64);
        $target = $this->event(KindsEnum::TEXT_NOTE->value, []);
        $target->setId($sourceId);
        $sources = $this->createMock(EventRepository::class);
        $sources->expects(self::exactly(2))->method('findHighlightSourceTargets')
            ->with([], [$sourceId])->willReturnOnConsecutiveCalls(
                ['eventIds' => [$sourceId => $target], 'coordinates' => []],
                ['eventIds' => [], 'coordinates' => []],
            );
        $highlight = $this->event(KindsEnum::HIGHLIGHTS->value, [['e', $sourceId]]);
        $visibility = $this->highlightSources($sources, true);
        [$controller, $response] = $this->request($highlight, $this->policy(), highlightSources: $visibility, request: $frameRequest);
        self::assertSame('event/_thread.html.twig', $controller->view);
        self::assertTrue($controller->parameters['loadDiscussion']);
        self::assertTrue($controller->parameters['threadOnly']);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $this->expectException(NotFoundHttpException::class);
        $this->request($highlight, $this->policy(), highlightSources: $visibility, request: $frameRequest);
    }

    public function testHighlightPageIgnoresUppercaseEventSourceTag(): void
    {
        [$controller, $response] = $this->request($this->event(KindsEnum::HIGHLIGHTS->value, [
            ['E', str_repeat('e', 64)],
        ]), $this->policy());

        self::assertNull($controller->parameters['source']);
        self::assertFalse($controller->parameters['interactive']);
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testGuestCanOpenHighlightWithOnlyTextAndUrlReferences(): void
    {
        $sources = $this->createMock(EventRepository::class);
        $sources->expects(self::never())->method('findHighlightSourceTargets');
        [$controller] = $this->request($this->event(KindsEnum::HIGHLIGHTS->value, [
            ['r', 'Print edition, p. 12'], ['r', 'https://example.test/edition'],
        ]), $this->policy(), highlightSources: $this->highlightSources($sources, true));

        self::assertSame('pages/highlight.html.twig', $controller->view);
        self::assertNull($controller->parameters['source']);
        self::assertFalse($controller->parameters['interactive']);
        self::assertSame([false, true], array_column($controller->parameters['refs']['annotations'], 'isLink'));
    }

    public function testGuestHighlightPageRejectsMissingExactSourceEvenWhenAnAddressIsPresent(): void
    {
        $exactId = str_repeat('d', 64);
        $sources = $this->createMock(EventRepository::class);
        $sources->expects(self::once())->method('findHighlightSourceTargets')
            ->with([], [$exactId])->willReturn(['eventIds' => [], 'coordinates' => []]);
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->expects(self::never())->method('getMetadata');

        $this->expectException(NotFoundHttpException::class);
        $this->request($this->event(KindsEnum::HIGHLIGHTS->value, [
            ['e', $exactId],
            ['a', '30023:' . self::AUTHOR . ':article'],
        ]), $this->policy(), $metadata, highlightSources: $this->highlightSources($sources, true));
    }

    public function testGuestHighlightPageAllowsALocallyStoredExactSource(): void
    {
        $exactId = str_repeat('d', 64);
        $source = $this->event(KindsEnum::TEXT_NOTE->value, []);
        $source->setId($exactId);
        $sources = $this->createMock(EventRepository::class);
        $sources->expects(self::once())->method('findHighlightSourceTargets')
            ->with([], [$exactId])->willReturn(['eventIds' => [$exactId => $source], 'coordinates' => []]);
        [$controller, $response] = $this->request($this->event(KindsEnum::HIGHLIGHTS->value, [
            ['e', strtoupper($exactId)],
        ]), $this->policy(), highlightSources: $this->highlightSources($sources, true));

        self::assertSame($exactId, $controller->parameters['source']['event_ref']);
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testGuestHighlightPagePreparesTheActualLocalCoordinateForRendering(): void
    {
        $coordinate = '30040:' . self::AUTHOR . ':Chapter:One';
        $source = $this->event(30040, [['d', 'Chapter:One']]);
        $source->setId(str_repeat('d', 64));
        $sources = $this->createMock(EventRepository::class);
        $sources->expects(self::once())->method('findHighlightSourceTargets')
            ->with([$coordinate], [])->willReturn(['eventIds' => [], 'coordinates' => [$coordinate => $source]]);
        [$controller] = $this->request($this->event(KindsEnum::HIGHLIGHTS->value, [
            ['a', '30040:' . strtoupper(self::AUTHOR) . ':Chapter:One', 'wss://relay.example'],
        ]), $this->policy(), highlightSources: $this->highlightSources($sources, true));

        $prepared = $controller->parameters['source'];
        self::assertSame($coordinate, $prepared['article_ref']);
        self::assertNull($prepared['event_ref']);
        $address = new Bech32($prepared['naddr']);
        self::assertSame('Chapter:One', $address->data->identifier);
        self::assertSame(['wss://relay.example'], $address->data->relays);
    }

    public function testHighlightPermalinkUsesVerifiedProjectionWhenTheGenericEventIsMissing(): void
    {
        $event = $this->event(KindsEnum::HIGHLIGHTS->value, [['context', 'Surrounding passage']]);
        $id = hash('sha256', json_encode([0, self::AUTHOR, $event->getCreatedAt(), $event->getKind(),
            $event->getTags(), $event->getContent()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $event->setId($id);
        $highlights = $this->createMock(HighlightRepository::class);
        $highlights->expects(self::once())->method('findOneBy')->with(['eventId' => $id])->willReturn(
            (new Highlight())->setEventId($id)->setRawEvent([
                'id' => $id, 'kind' => $event->getKind(), 'pubkey' => self::AUTHOR,
                'content' => $event->getContent(), 'tags' => $event->getTags(),
                'created_at' => $event->getCreatedAt(), 'sig' => $event->getSig(),
            ]),
        );
        [$controller] = $this->request($event, $this->policy(), projection: $highlights);

        self::assertSame('pages/highlight.html.twig', $controller->view);
        self::assertSame($id, $controller->parameters['event']->id);
    }

    public function testDeletedHighlightIsDeniedBeforeReadingTheSourceOrMetadata(): void
    {
        $sources = $this->createMock(EventRepository::class);
        $sources->expects(self::never())->method('findHighlightSourceTargets');
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->expects(self::never())->method('getMetadata');

        $this->expectException(NotFoundHttpException::class);
        $this->request($this->event(KindsEnum::HIGHLIGHTS->value, [['e', str_repeat('d', 64)]]),
            $this->policy('deleted'), $metadata, highlightSources: $this->highlightSources($sources, true));
    }

    /** @dataProvider rootHighlightVisibility */
    public function testRootHighlightVisibilityDoesNotHideTheReply(bool $anonymous, bool $sourceAvailable, bool $visible): void
    {
        $rootId = str_repeat('e', 64);
        $sourceId = str_repeat('d', 64);
        $root = $this->event(KindsEnum::HIGHLIGHTS->value, [['e', $sourceId]]);
        $root->setId($rootId);
        $root->setPubkey(str_repeat('c', 64));
        $reply = $this->event(KindsEnum::TEXT_NOTE->value, [['e', $rootId, '', 'root']]);

        $sources = $this->createMock(EventRepository::class);
        if ($anonymous) {
            $source = $this->event(KindsEnum::TEXT_NOTE->value, []);
            $source->setId($sourceId);
            $sources->expects(self::once())->method('findHighlightSourceTargets')
                ->with([], [$sourceId])
                ->willReturn(['eventIds' => $sourceAvailable ? [$sourceId => $source] : [], 'coordinates' => []]);
        } else {
            $sources->expects(self::never())->method('findHighlightSourceTargets');
        }

        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->expects(self::exactly($visible ? 2 : 1))->method('getMetadata');
        [$controller, $response] = $this->request(
            $reply,
            $this->policy(),
            $metadata,
            highlightSources: $this->highlightSources($sources, $anonymous),
            rootEvent: $root,
        );

        self::assertSame(self::ID, $controller->parameters['event']->id);
        self::assertSame($visible ? $rootId : null, $controller->parameters['opEvent']?->id);
        self::assertTrue($controller->parameters['hasHighlightOp']);
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    public static function rootHighlightVisibility(): iterable
    {
        yield 'guest with missing source' => [true, false, false];
        yield 'guest with local source' => [true, true, true];
        yield 'signed-in reader with missing source' => [false, false, true];
    }

    public function testEmbeddedHighlightMakesAnOtherwisePublicEventResponsePrivate(): void
    {
        [, $response] = $this->request(
            $this->event(65000, []),
            $this->policy(),
            renderedContent: '<span hidden data-highlight-embed data-turbo-temporary></span>',
        );

        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    /** @dataProvider legacyCases */
    public function testOtherKindsAndWarningOrScopeRemainOnExistingPath(int $kind, array $tags): void
    {
        [$controller, $response] = $this->request($this->event($kind, $tags), $this->policy('deleted'));
        self::assertNull($controller->parameters['eventPresentation']);
        self::assertSame($tags, $controller->parameters['event']->tags);
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
    }

    public static function legacyCases(): iterable
    {
        yield 'unknown scoped kind' => [65000, [['h', 'private-group']]];
        yield 'comment specialist' => [1111, [['A', 'scope']]];
        yield 'chapter fallback' => [30041, []];
        yield 'warning' => [1, [['content-warning', 'warning']]];
        yield 'sensitive label' => [1, [['t', 'nsfw']]];
        yield 'scoped note' => [1, [['h', 'private-group']]];
        yield 'community note' => [1, [['A', 'scope']]];
        yield 'legacy community coordinate' => [1, [['a', '34550:' . self::AUTHOR . ':community', 'wss://relay.example']]];
        yield 'legacy positional root' => [1, [['e', str_repeat('d', 64)]]];
        yield 'legacy positional root and reply' => [1, [['e', str_repeat('d', 64), 'wss://relay.example'], ['e', str_repeat('e', 64)]]];
        yield 'unmarked alongside mention' => [1, [['e', str_repeat('d', 64), '', 'mention'], ['e', str_repeat('e', 64)]]];
        yield 'marked reply only' => [1, [['e', str_repeat('d', 64), '', 'reply']]];
        yield 'conflicting markers' => [1, [['e', str_repeat('d', 64), 'reply', 'mention']]];
        yield 'malformed e tag' => [1, [['e']]];
        yield 'malformed a tag' => [1, [['a', null]]];
        yield 'malformed a coordinate string' => [1, [['a', 'not-a-coordinate']]];
        yield 'malformed a coordinate pubkey' => [1, [['a', '30040:not-a-pubkey:identifier']]];
        // A self-root is ignored by the existing OP resolver.
        yield 'threaded note' => [1, [['e', self::ID, '', 'root']]];
    }

    /** @dataProvider mediaKinds */
    public function testMediaDetailUsesTheAuthorizedSignedRevision(int $kind, array $tags, ?string $dTag): void
    {
        [$controller, $response] = $this->request($this->event($kind, $tags), $this->policy());
        self::assertSame('event/index.html.twig', $controller->view);
        self::assertTrue($controller->parameters['interactiveMedia']);
        self::assertSame($dTag === null ? null : $kind . ':' . self::AUTHOR . ':' . $dTag, $controller->parameters['mediaCoordinate']);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public static function mediaKinds(): iterable
    {
        yield [20, [], null];
        yield [21, [], null];
        yield [22, [], null];
        yield [34235, [['d', 'film'], ['d', 'ignore']], 'film'];
        yield [34236, [], ''];
    }

    /** @dataProvider deniedMedia */
    public function testDeniedMediaCannotBeRenderedOrUsedToReadTheDiscussion(array $tags, string $reason): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->request($this->event(20, $tags), $this->policy($reason),
            request: new Request(['discussion' => '1'], server: ['HTTP_TURBO_FRAME' => 'event-discussion']));
    }

    public static function deniedMedia(): iterable
    {
        yield 'scoped' => [[['h', 'private']], ''];
        yield 'muted' => [[], 'muted'];
        yield 'deleted' => [[], 'deleted'];
    }

    public function testReadableWarnedAndProtectedMediaRetainTheirDetailWithoutNewActions(): void
    {
        foreach ([[['content-warning']], [['-']]] as $tags) {
            [$controller, $response] = $this->request($this->event(21, $tags), $this->policy());
            self::assertFalse($controller->parameters['interactiveMedia']);
            self::assertSame('event/index.html.twig', $controller->view);
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        }
    }

    private function event(int $kind, array $tags): Event
    {
        $event = new Event();
        $event->setId(self::ID);
        $event->setKind($kind);
        $event->setPubkey(self::AUTHOR);
        $event->setContent('Full body with https://example.test/');
        $event->setCreatedAt(123);
        $event->setTags($tags);
        $event->setSig(str_repeat('f', 128));
        return $event;
    }

    private function request(
        Event $event,
        EventPreviewAccessPolicy $policy,
        ?RedisCacheService $metadata = null,
        ?string $identifier = null,
        ?HighlightSourceVisibility $highlightSources = null,
        ?Event $rootEvent = null,
        string $renderedContent = 'rendered',
        ?HighlightRepository $projection = null,
        ?Request $request = null,
        ?ArticleRepository $articles = null,
        bool $eventStored = true,
        ?NostrEventVerifier $articleVerifier = null,
    ): array
    {
        $controller = new class($this->createMock(ArticleEventProjector::class), $this->createMock(ContentAuthorAccessPolicy::class)) extends EventController {
            public string $view = '';
            public array $parameters = [];
            public string $renderedContent = 'rendered';
            public function render(string $view, array $parameters = [], ?Response $response = null): Response
            {
                $this->view = $view;
                $this->parameters = $parameters;
                return $response ?? new Response($this->renderedContent);
            }
        };
        $controller->renderedContent = $renderedContent;
        if ($event->getKind() === KindsEnum::LONGFORM->value) {
            $container = new Container();
            $routes = (new AttributeRouteControllerLoader())->load(ArticleController::class);
            $container->set('router', new UrlGenerator($routes, new RequestContext()));
            $controller->setContainer($container);
        }
        $repository = $this->createMock(EventRepository::class);
        if ($rootEvent === null) {
            $repository->expects(self::once())->method('findById')->with($event->getId())->willReturn($eventStored && $projection === null ? $event : null);
        } else {
            $repository->expects(self::exactly(2))->method('findById')
                ->willReturnCallback(static fn (string $id): ?Event => match ($id) {
                    self::ID => $event,
                    $rootEvent->getId() => $rootEvent,
                    default => null,
                });
        }
        $client = $this->createMock(NostrClient::class);
        $client->expects(self::never())->method('getEventById');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $logger = new NullLogger();
        $highlightSources ??= $this->highlightSources($this->createMock(EventRepository::class), false);
        $response = $controller->index(
            $identifier ?? (new NostrNip19Service())->encodeNote($event->getId()), $request ?? new Request(),
            $metadata ?? $this->createMock(RedisCacheService::class),
            new NostrLinkParser($logger), $logger, $repository, $bus, $client,
            $this->createMock(GenericEventProjector::class),
            $this->createMock(UserRelayListService::class), $policy,
            new EventPresentationFactory(new RecordIdentityService(), new NostrNip19Service()),
            $highlightSources,
            articleRepository: $articles ?? $this->createStub(ArticleRepository::class),
            highlightPage: new HighlightPage($projection ?? $this->createMock(HighlightRepository::class),
                $this->makeHighlightVerifier(), $policy, $highlightSources),
            eventVerifier: $articleVerifier,
        );
        return [$controller, $response];
    }

    private function highlightSources(EventRepository $events, bool $anonymous): HighlightSourceVisibility
    {
        $security = $this->createMock(Security::class);
        if (!$anonymous) {
            $user = $this->createMock(UserInterface::class);
            $user->method('getUserIdentifier')->willReturn((new NostrNip19Service())->encodeNpub(self::VIEWER));
            $security->method('getUser')->willReturn($user);
        }

        return $this->makeHighlightVisibility($events, security: $security);
    }

    private function policy(string $reason = ''): EventPreviewAccessPolicy
    {
        $deletions = $this->createMock(DeletedEventRepository::class);
        $deletions->method('isSuppressed')->willReturn($reason === 'deleted');
        $hidden = $this->createStub(HiddenCoordinateRepository::class);
        $hidden->method('isHidden')->willReturn($reason === 'hidden');
        $security = $this->createMock(Security::class);
        $mutes = $this->createMock(UserMuteListService::class);
        if (in_array($reason, ['muted', 'failure', 'authorized member'], true)) {
            $user = $this->createMock(UserInterface::class);
            $user->method('getUserIdentifier')->willReturn(self::VIEWER);
            $user->method('getRoles')->willReturn($reason === 'authorized member' ? ['ROLE_ESSAYIST_MEMBER'] : []);
            $security->method('getUser')->willReturn($user);
            if ($reason === 'failure') {
                $mutes->method('getMutedPubkeysStrict')->willThrowException(new \RuntimeException('unavailable'));
            } elseif ($reason === 'muted') {
                $mutes->method('getMutedPubkeysStrict')->willReturn([self::AUTHOR]);
            }
        }

        return new EventPreviewAccessPolicy(
            $this->createMock(ContentAuthorAccessPolicy::class),
            $deletions,
            $hidden,
            new RecordIdentityService(),
            $security,
            $mutes,
            new NostrKeyService(),
            new NullLogger(),
            new ArticleAccessService(new NostrIdentityService(
                $this->createMock(Nip19DecoderInterface::class),
                $this->createMock(Nip19EncoderInterface::class),
            )),
        );
    }
}
