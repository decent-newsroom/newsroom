<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\EventController;
use App\Dto\UserMetadata;
use App\Entity\Event;
use App\Repository\ArticleRepository;
use App\Repository\DeletedEventRepository;
use App\Repository\EventRepository;
use App\Repository\HiddenCoordinateRepository;
use App\Service\ArticleEventProjector;
use App\Service\Cache\RedisCacheService;
use App\Service\EventWorkspace\EventPreviewAccessPolicy;
use App\Service\GenericEventProjector;
use App\Service\Graph\RecordIdentityService;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\NostrIdentityService;
use App\Service\Nostr\NostrKeyService;
use App\Service\Nostr\NostrLinkParser;
use App\Service\Nostr\NostrNip19Service;
use App\Service\Nostr\UserRelayListService;
use App\Service\Reader\ArticleAccessService;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\UserMuteListService;
use App\Util\CommonMark\Converter;
use DecentNewsroom\NostrKernelBundle\Contract\Nip19\Nip19DecoderInterface;
use DecentNewsroom\NostrKernelBundle\Contract\Nip19\Nip19EncoderInterface;
use nostriphant\NIP19\Bech32;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

final class EventControllerLocalReadTest extends TestCase
{
    private const ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const AUTHOR = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** @dataProvider missingIdentifiers */
    public function testMissingReadsNeverFetchProjectOrDispatch(string $identifier, string $type, string $method, bool $canFetch, bool $hidden = false): void
    {
        $repository = $this->createMock(EventRepository::class);
        if ($type === 'naddr') {
            $repository->expects(self::once())->method('findByNaddr')
                ->with(30818, self::AUTHOR, '  ident:part  ')->willReturn(null);
            $repository->expects(self::never())->method('findById');
        } else {
            $repository->expects(self::once())->method('findById')->with(self::ID)->willReturn(null);
            $repository->expects(self::never())->method('findByNaddr');
        }
        $client = $this->createMock(NostrClient::class);
        $client->expects(self::never())->method('getEventById');
        $client->expects(self::never())->method('getEventByNaddr');
        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects(self::never())->method('projectEventFromNostrEvent');
        $articles = $this->createMock(ArticleEventProjector::class);
        $articles->expects(self::never())->method('projectArticleFromEvent');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $relays = $this->createMock(UserRelayListService::class);
        $relays->expects(self::never())->method('getRelaysForEventLookupCacheOrDb');
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->expects(self::never())->method('getMetadata');
        $authorAccess = $this->createMock(ContentAuthorAccessPolicy::class);
        $controller = new class($articles, $authorAccess) extends EventController {
            public string $view = '';
            public array $parameters = [];
            public function render(string $view, array $parameters = [], ?Response $response = null): Response
            {
                $this->view = $view;
                $this->parameters = $parameters;
                return new Response('local');
            }
        };
        $logger = new NullLogger();
        $hiddenCoordinates = $this->createMock(HiddenCoordinateRepository::class);
        $hiddenCoordinates->method('isHidden')->willReturn($hidden);
        $previewAccess = new EventPreviewAccessPolicy(
            $authorAccess, $this->createMock(DeletedEventRepository::class), $hiddenCoordinates, new RecordIdentityService(),
            $this->createMock(Security::class), $this->createMock(UserMuteListService::class),
            new NostrKeyService(), $logger, new ArticleAccessService(new NostrIdentityService(
                $this->createMock(Nip19DecoderInterface::class), $this->createMock(Nip19EncoderInterface::class),
            )),
        );
        $response = $controller->index(
            $identifier, Request::create('/', $method), $metadata, new NostrLinkParser($logger),
            $logger, $repository, $bus, $client, $projector, $relays, $previewAccess,
        );
        self::assertSame('event/local_unavailable.html.twig', $controller->view);
        self::assertSame($canFetch ? $identifier : null, $controller->parameters['identifier']);
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public static function missingIdentifiers(): iterable
    {
        $nip19 = new NostrNip19Service();
        $identifiers = [
            'note' => [$nip19->encodeNote(self::ID), 'note', true],
            'nevent with untrusted hint' => [(string) Bech32::nevent(id: self::ID, relays: ['wss://hint.example'], author: self::AUTHOR, kind: 1), 'nevent', true],
            'draft hint' => [(string) Bech32::nevent(id: self::ID, relays: [], author: self::AUTHOR, kind: 30024), 'nevent', false],
            'address with exact identifier' => [$nip19->encodeAddr(self::AUTHOR, '  ident:part  ', 30818), 'naddr', true],
        ];
        foreach ($identifiers as $name => [$identifier, $type, $canFetch]) {
            foreach (['GET', 'HEAD'] as $method) {
                yield "$name $method" => [$identifier, $type, $method, $canFetch];
            }
        }
        yield 'hidden address' => [$identifiers['address with exact identifier'][0], 'naddr', 'GET', false, true];
    }

    public function testMissingTemplateExposesExplicitFetchOnly(): void
    {
        $template = file_get_contents(dirname(__DIR__, 3) . '/templates/event/local_unavailable.html.twig');
        self::assertIsString($template);
        self::assertStringContainsString('event_workspace.target.missing', $template);
        self::assertStringContainsString("include 'event/_browser_fetch.html.twig'", $template);
        $template = file_get_contents(dirname(__DIR__, 3) . '/templates/event/_browser_fetch.html.twig');
        self::assertIsString($template);
        self::assertStringContainsString('data-controller="content--browser-event-fetch"', $template);
        self::assertStringContainsString('data-action="content--browser-event-fetch#fetch"', $template);
        self::assertStringNotContainsString('<form', $template);
        $controller = file_get_contents(dirname(__DIR__, 3) . '/assets/controllers/content/browser_event_fetch_controller.js');
        self::assertIsString($controller);
        self::assertStringNotContainsString('connect()', str_replace('disconnect()', '', $controller));
    }

    public function testLocalHitRendersUnderLocalMetadataAndConversionGuards(): void
    {
        $event = new Event();
        $event->setId(self::ID);
        $event->setPubkey(self::AUTHOR);
        $event->setKind(65000);
        $event->setTags([]);
        $event->setContent('local body');
        $event->setSig(str_repeat('f', 128));
        $event->setCreatedAt(123);
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())->method('findById')->with(self::ID)->willReturn($event);
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->expects(self::once())->method('getMetadata')->with(self::AUTHOR, false)
            ->willReturn(UserMetadata::createDefault(self::AUTHOR));
        $metadata->expects(self::once())->method('withLocalMetadataOnly')
            ->willReturnCallback(static fn (callable $read): mixed => $read());
        $converter = $this->createMock(Converter::class);
        $converter->expects(self::once())->method('withLocalRendering')
            ->willReturnCallback(static fn (callable $read): mixed => $read());
        $controller = new class($this->createMock(ArticleEventProjector::class), $this->createMock(ContentAuthorAccessPolicy::class)) extends EventController {
            public function render(string $view, array $parameters = [], ?Response $response = null): Response
            {
                return new Response($view);
            }
        };
        $client = $this->createMock(NostrClient::class);
        $client->expects(self::never())->method('getEventById');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects(self::never())->method('projectEventFromNostrEvent');
        $logger = new NullLogger();
        $response = $controller->index(
            (new NostrNip19Service())->encodeNote(self::ID), new Request(), $metadata,
            new NostrLinkParser($logger), $logger, $repository, $bus, $client, $projector,
            $this->createMock(UserRelayListService::class), converter: $converter,
        );
        self::assertSame('event/index.html.twig', $response->getContent());
    }

    public function testDraftWithoutProjectionIsNotExposedOrProjectedOnRead(): void
    {
        $draft = new Event();
        $draft->setId(self::ID);
        $draft->setPubkey(self::AUTHOR);
        $draft->setKind(30024);
        $draft->setTags([['d', 'draft']]);
        $draft->setContent('private');
        $draft->setSig(str_repeat('f', 128));
        $draft->setCreatedAt(123);
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())->method('findByNaddr')->with(30024, self::AUTHOR, 'draft')->willReturn($draft);
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::once())->method('findOneBy')->willReturn(null);
        $projector = $this->createMock(ArticleEventProjector::class);
        $projector->expects(self::never())->method('projectArticleFromEvent');
        $controller = new EventController($projector, $this->createMock(ContentAuthorAccessPolicy::class));
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $logger = new NullLogger();
        $this->expectException(NotFoundHttpException::class);
        $controller->index(
            (new NostrNip19Service())->encodeAddr(self::AUTHOR, 'draft', 30024),
            new Request(), $this->createMock(RedisCacheService::class), new NostrLinkParser($logger),
            $logger, $repository, $bus, $this->createMock(NostrClient::class),
            $this->createMock(GenericEventProjector::class), $this->createMock(UserRelayListService::class),
            articleRepository: $articles,
        );
    }

    /** @dataProvider longformRedirects */
    public function testLongformAddressRedirectsToTheArticlePage(string $slug, array $relays, string $expectedRoute): void
    {
        $controller = new class($this->createMock(ArticleEventProjector::class), $this->createMock(ContentAuthorAccessPolicy::class)) extends EventController {
            public array $parameters = [];
            public function redirectToRoute(string $route, array $parameters = [], int $status = 302): RedirectResponse
            {
                $this->parameters = $parameters;
                return new RedirectResponse('/' . $route, $status);
            }
        };
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::never())->method('findByNaddr');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $client = $this->createMock(NostrClient::class);
        $client->expects(self::never())->method('getEventByNaddr');
        $logger = new NullLogger();
        $nip19 = new NostrNip19Service();
        $naddr = $nip19->encodeAddr(self::AUTHOR, $slug, 30023, $relays);
        $response = $controller->index(
            $naddr,
            new Request(), $this->createMock(RedisCacheService::class), new NostrLinkParser($logger),
            $logger, $repository, $bus, $client, $this->createMock(GenericEventProjector::class),
            $this->createMock(UserRelayListService::class),
        );
        self::assertSame('/' . $expectedRoute, $response->getTargetUrl());
        $parameters = ['npub' => $nip19->encodeNpub(self::AUTHOR)];
        if ($slug !== '') {
            $parameters['slug'] = $slug;
        }
        if ($relays !== []) {
            $parameters['source'] = $naddr;
        }
        self::assertSame($parameters, $controller->parameters);
    }

    public static function longformRedirects(): iterable
    {
        yield 'empty identifier' => ['', [], 'author-article-empty'];
        yield 'with relay hint' => ['literal%2Fslug:part', ['wss://relay.example.com'], 'author-article-slug'];
    }

    public function testEmptyChapterAddressRedirectsWithoutChangingItsIdentity(): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::never())->method('findByNaddr');
        $controller = new class($this->createMock(ArticleEventProjector::class), $this->createMock(ContentAuthorAccessPolicy::class)) extends EventController {
            public array $parameters = [];
            public function redirectToRoute(string $route, array $parameters = [], int $status = 302): RedirectResponse
            {
                $this->parameters = $parameters;
                return new RedirectResponse('/' . $route, $status);
            }
        };
        $client = $this->createMock(NostrClient::class);
        $client->expects(self::never())->method('getEventByNaddr');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $logger = new NullLogger();
        $naddr = (new NostrNip19Service())->encodeAddr(self::AUTHOR, '', 30041);
        $response = $controller->index(
            $naddr,
            new Request(), $this->createMock(RedisCacheService::class), new NostrLinkParser($logger),
            $logger, $repository, $bus, $client, $this->createMock(GenericEventProjector::class),
            $this->createMock(UserRelayListService::class),
        );
        self::assertSame('/chapter', $response->getTargetUrl());
        self::assertSame(['naddr' => $naddr], $controller->parameters);
    }
}
