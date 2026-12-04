<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Entity\Event;
use App\Enum\KindsEnum;
use App\Message\FetchEventFromRelaysMessage;
use App\MessageHandler\FetchEventFromRelaysHandler;
use App\Repository\EventRepository;
use App\Service\ArticleEventProjector;
use App\Service\BooksChapterLookup;
use App\Service\GenericEventProjector;
use App\Service\Nostr\EventLookupKey;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\UserRelayListService;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

final class FetchEventFromRelaysHandlerTest extends TestCase
{
    public function testNaddrLookupEnrichesRelaysAndPublishesFound(): void
    {
        $pubkey = str_repeat('b', 64);
        $identifier = 'wiki-entry';
        $lookupKey = EventLookupKey::forNaddr(KindsEnum::WIKI->value, $pubkey, $identifier);
        $rawEvent = $this->rawEvent(str_repeat('a', 64), KindsEnum::WIKI->value, $pubkey, $identifier);
        $persisted = $this->eventEntity($rawEvent);

        $eventRepository = $this->createMock(EventRepository::class);
        $eventRepository->expects(self::once())
            ->method('findByNaddr')
            ->with(KindsEnum::WIKI->value, $pubkey, $identifier)
            ->willReturn(null);

        $userRelayListService = $this->createMock(UserRelayListService::class);
        $userRelayListService->expects(self::once())
            ->method('getRelaysForFetching')
            ->with($pubkey)
            ->willReturn(['wss://author.example', 'wss://hint.example']);

        $nostrClient = $this->createMock(NostrClient::class);
        $nostrClient->expects(self::once())
            ->method('getEventByNaddr')
            ->willReturnCallback(function (
                array $decoded,
                bool $hintOnly = false,
                bool $allowRelayListNetworkFetch = true,
                ?int $gatewayTimeout = null,
                ?int $directTimeout = null,
            ) use ($rawEvent): object {
                TestCase::assertSame(['wss://hint.example', 'wss://author.example'], $decoded['relays']);
                TestCase::assertFalse($hintOnly);
                TestCase::assertTrue($allowRelayListNetworkFetch);
                TestCase::assertSame(15, $gatewayTimeout);
                TestCase::assertSame(10, $directTimeout);

                return $rawEvent;
            });

        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects(self::once())
            ->method('projectEventFromNostrEvent')
            ->with($rawEvent, 'wss://hint.example')
            ->willReturn($persisted);

        $booksLookup = $this->createMock(BooksChapterLookup::class);
        $booksLookup->expects(self::never())->method('findLocally');

        $hub = $this->hubExpecting($lookupKey, 'found', $rawEvent->id);

        $this->handler(
            $nostrClient,
            $eventRepository,
            $projector,
            $hub,
            $userRelayListService,
            booksLookup: $booksLookup,
        )(new FetchEventFromRelaysMessage(
            lookupKey: $lookupKey,
            type: 'naddr',
            kind: KindsEnum::WIKI->value,
            pubkey: $pubkey,
            identifier: $identifier,
            relays: ['wss://hint.example'],
        ));
    }

    public function testPublishesNotFoundWhenRelaysReturnNoEvent(): void
    {
        $pubkey = str_repeat('c', 64);
        $identifier = 'missing';
        $lookupKey = EventLookupKey::forNaddr(KindsEnum::WIKI->value, $pubkey, $identifier);

        $eventRepository = $this->createMock(EventRepository::class);
        $eventRepository->expects(self::once())
            ->method('findByNaddr')
            ->willReturn(null);

        $userRelayListService = $this->createMock(UserRelayListService::class);
        $userRelayListService->expects(self::once())
            ->method('getRelaysForFetching')
            ->willReturn([]);

        $nostrClient = $this->createMock(NostrClient::class);
        $nostrClient->expects(self::once())
            ->method('getEventByNaddr')
            ->willReturn(null);

        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects(self::never())
            ->method('projectEventFromNostrEvent');

        $this->handler(
            $nostrClient,
            $eventRepository,
            $projector,
            $this->hubExpecting($lookupKey, 'not_found'),
            $userRelayListService,
        )(new FetchEventFromRelaysMessage(
            lookupKey: $lookupKey,
            type: 'naddr',
            kind: KindsEnum::WIKI->value,
            pubkey: $pubkey,
            identifier: $identifier,
        ));
    }

    public function testPublishesErrorWhenProjectionFailsAfterRelayHit(): void
    {
        $eventId = str_repeat('d', 64);
        $pubkey = str_repeat('e', 64);
        $lookupKey = EventLookupKey::forNevent($eventId);
        $rawEvent = $this->rawEvent($eventId, 1, $pubkey, '');

        $eventRepository = $this->createMock(EventRepository::class);
        $eventRepository->expects(self::once())
            ->method('findById')
            ->with($eventId)
            ->willReturn(null);

        $userRelayListService = $this->createMock(UserRelayListService::class);
        $userRelayListService->expects(self::once())
            ->method('getRelaysForFetching')
            ->with($pubkey)
            ->willReturn(['wss://author.example']);

        $nostrClient = $this->createMock(NostrClient::class);
        $nostrClient->expects(self::once())
            ->method('getEventById')
            ->willReturn($rawEvent);

        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects(self::once())
            ->method('projectEventFromNostrEvent')
            ->willThrowException(new \RuntimeException('database unavailable'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())
            ->method('error')
            ->with(
                self::anything(),
                self::callback(static fn(array $context): bool => ($context['event_id'] ?? null) === $eventId && ($context['kind'] ?? null) === 1),
            );

        $this->handler(
            $nostrClient,
            $eventRepository,
            $projector,
            $this->hubExpecting($lookupKey, 'error'),
            $userRelayListService,
            $logger,
        )(new FetchEventFromRelaysMessage(
            lookupKey: $lookupKey,
            type: 'nevent',
            eventId: $eventId,
            pubkey: $pubkey,
            relays: ['wss://hint.example'],
        ));
    }

    public function testRelayFailureIsNotReportedAsNotFound(): void
    {
        $eventId = str_repeat('d', 64);
        $lookupKey = EventLookupKey::forNevent($eventId);
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findById')->with($eventId)->willReturn(null);
        $client = $this->createMock(NostrClient::class);
        $client->method('getEventById')->willThrowException(new \RuntimeException('relay unavailable'));
        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects(self::never())->method('projectEventFromNostrEvent');

        $this->handler(
            $client,
            $repository,
            $projector,
            $this->hubExpecting($lookupKey, 'error'),
            $this->createMock(UserRelayListService::class),
        )(new FetchEventFromRelaysMessage(lookupKey: $lookupKey, type: 'nevent', eventId: $eventId));
    }

    public function testArticleProjectionFailureIsNotReportedAsFound(): void
    {
        $eventId = str_repeat('d', 64);
        $lookupKey = EventLookupKey::forNevent($eventId);
        $rawEvent = $this->rawEvent($eventId, KindsEnum::LONGFORM->value, str_repeat('e', 64), 'article');
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findById')->with($eventId)->willReturn(null);
        $client = $this->createMock(NostrClient::class);
        $client->method('getEventById')->willReturn($rawEvent);
        $projector = $this->createMock(GenericEventProjector::class);
        $projector->method('projectEventFromNostrEvent')->willReturn($this->eventEntity($rawEvent));
        $articleProjector = $this->createMock(ArticleEventProjector::class);
        $articleProjector->expects(self::once())->method('projectArticleFromEvent')
            ->willThrowException(new \RuntimeException('projection failed'));

        $this->handler(
            $client,
            $repository,
            $projector,
            $this->hubExpecting($lookupKey, 'error'),
            $this->createMock(UserRelayListService::class),
            articleProjector: $articleProjector,
        )(new FetchEventFromRelaysMessage(lookupKey: $lookupKey, type: 'nevent', eventId: $eventId));
    }

    public function testStoredArticleEventIsProjectedBeforeReportingFound(): void
    {
        $eventId = str_repeat('d', 64);
        $lookupKey = EventLookupKey::forNevent($eventId);
        $rawEvent = $this->rawEvent($eventId, KindsEnum::LONGFORM->value, str_repeat('e', 64), 'article');
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findById')->with($eventId)->willReturn($this->eventEntity($rawEvent));
        $client = $this->createMock(NostrClient::class);
        $client->expects(self::never())->method('getEventById');
        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects(self::never())->method('projectEventFromNostrEvent');
        $articleProjector = $this->createMock(ArticleEventProjector::class);
        $articleProjector->expects(self::once())->method('projectArticleFromEvent')
            ->with(self::callback(static fn (object $event): bool => $event == $rawEvent), 'async-fetch-local');

        $this->handler(
            $client,
            $repository,
            $projector,
            $this->hubExpecting($lookupKey, 'found', $eventId),
            $this->createMock(UserRelayListService::class),
            articleProjector: $articleProjector,
        )(new FetchEventFromRelaysMessage(lookupKey: $lookupKey, type: 'nevent', eventId: $eventId));
    }

    public function testStoredArticleProjectionFailureIsReportedAsError(): void
    {
        $eventId = str_repeat('d', 64);
        $lookupKey = EventLookupKey::forNevent($eventId);
        $rawEvent = $this->rawEvent($eventId, KindsEnum::LONGFORM->value, str_repeat('e', 64), 'article');
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findById')->willReturn($this->eventEntity($rawEvent));
        $articleProjector = $this->createMock(ArticleEventProjector::class);
        $articleProjector->expects(self::once())->method('projectArticleFromEvent')
            ->willThrowException(new \RuntimeException('projection failed'));

        $this->handler(
            $this->createMock(NostrClient::class),
            $repository,
            $this->createMock(GenericEventProjector::class),
            $this->hubExpecting($lookupKey, 'error'),
            $this->createMock(UserRelayListService::class),
            articleProjector: $articleProjector,
        )(new FetchEventFromRelaysMessage(lookupKey: $lookupKey, type: 'nevent', eventId: $eventId));
    }

    public function testPublicationChapterFetchInvalidatesMagazineAndChapterCaches(): void
    {
        $pubkey = str_repeat('1', 64);
        $identifier = 'intro';
        $lookupKey = EventLookupKey::forNaddr(30041, $pubkey, $identifier);
        $rawEvent = $this->rawEvent(str_repeat('2', 64), 30041, $pubkey, $identifier);
        $persisted = $this->eventEntity($rawEvent);

        $eventRepository = $this->createMock(EventRepository::class);
        $eventRepository->expects(self::once())
            ->method('findByNaddr')
            ->with(30041, $pubkey, $identifier)
            ->willReturn(null);

        $userRelayListService = $this->createMock(UserRelayListService::class);
        $userRelayListService->expects(self::once())
            ->method('getRelaysForFetching')
            ->with($pubkey)
            ->willReturn([]);

        $nostrClient = $this->createMock(NostrClient::class);
        $nostrClient->expects(self::once())
            ->method('getEventByNaddr')
            ->willReturn($rawEvent);

        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects(self::once())
            ->method('projectEventFromNostrEvent')
            ->willReturn($persisted);

        $cache = $this->createMock(CacheItemPoolInterface::class);
        $cache->expects(self::exactly(2))
            ->method('deleteItem')
            ->withConsecutive(
                ['magazine_chapters_frame_weekly'],
                ['chapter_' . $rawEvent->id],
            )
            ->willReturn(true);

        $this->handler(
            $nostrClient,
            $eventRepository,
            $projector,
            $this->hubExpecting($lookupKey, 'found', $rawEvent->id),
            $userRelayListService,
            cache: $cache,
        )(new FetchEventFromRelaysMessage(
            lookupKey: $lookupKey,
            type: 'naddr',
            kind: 30041,
            pubkey: $pubkey,
            identifier: $identifier,
            mag: 'weekly',
        ));
    }

    public function testIndexedChapterIsReportedWithoutPersistingOrContactingRelays(): void
    {
        $pubkey = str_repeat('5', 64);
        $identifier = 'intro';
        $lookupKey = EventLookupKey::forNaddr(30041, $pubkey, $identifier);
        $rawEvent = $this->rawEvent(str_repeat('6', 64), 30041, $pubkey, $identifier);
        $chapter = $this->eventEntity($rawEvent);

        $eventRepository = $this->createMock(EventRepository::class);
        $eventRepository->expects(self::once())->method('findByNaddr')->willReturn(null);

        $booksLookup = $this->createMock(BooksChapterLookup::class);
        $booksLookup->expects(self::once())->method('findLocally')
            ->with($pubkey, $identifier, true)->willReturn($chapter);

        $nostrClient = $this->createMock(NostrClient::class);
        $nostrClient->expects(self::never())->method('getEventByNaddr');
        $userRelayListService = $this->createMock(UserRelayListService::class);
        $userRelayListService->expects(self::never())->method('getRelaysForFetching');

        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects(self::never())->method('projectEventFromNostrEvent');

        $this->handler(
            $nostrClient,
            $eventRepository,
            $projector,
            $this->hubExpecting($lookupKey, 'found', $rawEvent->id),
            $userRelayListService,
            booksLookup: $booksLookup,
        )(new FetchEventFromRelaysMessage(
            lookupKey: $lookupKey,
            type: 'naddr',
            kind: 30041,
            pubkey: $pubkey,
            identifier: $identifier,
        ));
    }

    public function testBooksIndexMissFallsBackToRelaysInWorker(): void
    {
        $pubkey = str_repeat('7', 64);
        $identifier = 'intro';
        $lookupKey = EventLookupKey::forNaddr(30041, $pubkey, $identifier);
        $rawEvent = $this->rawEvent(str_repeat('8', 64), 30041, $pubkey, $identifier);

        $eventRepository = $this->createMock(EventRepository::class);
        $eventRepository->method('findByNaddr')->willReturn(null);
        $booksLookup = $this->createMock(BooksChapterLookup::class);
        $booksLookup->expects(self::once())->method('findLocally')
            ->with($pubkey, $identifier, true)->willReturn(null);
        $userRelayListService = $this->createMock(UserRelayListService::class);
        $userRelayListService->method('getRelaysForFetching')->willReturn([]);
        $nostrClient = $this->createMock(NostrClient::class);
        $nostrClient->expects(self::once())->method('getEventByNaddr')->willReturn($rawEvent);
        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects(self::once())->method('projectEventFromNostrEvent')
            ->with($rawEvent, 'async-fetch')
            ->willReturn($this->eventEntity($rawEvent));

        $this->handler($nostrClient, $eventRepository, $projector,
            $this->hubExpecting($lookupKey, 'found', $rawEvent->id), $userRelayListService,
            booksLookup: $booksLookup,
        )(new FetchEventFromRelaysMessage(
            lookupKey: $lookupKey,
            type: 'naddr',
            kind: 30041,
            pubkey: $pubkey,
            identifier: $identifier,
        ));
    }

    public function testAlreadyStoredPublicationChapterInvalidatesCacheAndPublishesFound(): void
    {
        $pubkey = str_repeat('3', 64);
        $identifier = 'intro';
        $lookupKey = EventLookupKey::forNaddr(30041, $pubkey, $identifier);
        $event = $this->eventEntity($this->rawEvent(str_repeat('4', 64), 30041, $pubkey, $identifier));

        $eventRepository = $this->createMock(EventRepository::class);
        $eventRepository->expects(self::once())
            ->method('findByNaddr')
            ->with(30041, $pubkey, $identifier)
            ->willReturn($event);

        $nostrClient = $this->createMock(NostrClient::class);
        $nostrClient->expects(self::never())->method('getEventByNaddr');
        $booksLookup = $this->createMock(BooksChapterLookup::class);
        $booksLookup->expects(self::never())->method('findLocally');

        $cache = $this->createMock(CacheItemPoolInterface::class);
        $cache->expects(self::exactly(2))
            ->method('deleteItem')
            ->withConsecutive(
                ['magazine_chapters_frame_weekly'],
                ['chapter_' . $event->getId()],
            )
            ->willReturn(true);

        $this->handler(
            $nostrClient,
            $eventRepository,
            $this->createMock(GenericEventProjector::class),
            $this->hubExpecting($lookupKey, 'found', $event->getId()),
            $this->createMock(UserRelayListService::class),
            cache: $cache,
            booksLookup: $booksLookup,
        )(new FetchEventFromRelaysMessage(
            lookupKey: $lookupKey,
            type: 'naddr',
            kind: 30041,
            pubkey: $pubkey,
            identifier: $identifier,
            mag: 'weekly',
        ));
    }

    /** @dataProvider workspaceResults */
    public function testWorkspaceDiscoveryIsBoundedPublicAddressOnlyAndNeverPublishes(
        int $kind, string $outcome, bool $persisted,
    ): void {
        $pubkey = str_repeat('b', 64);
        $raw = $this->rawEvent(str_repeat('a', 64), $kind, $pubkey, 'section:one');
        if ($outcome === 'wrong-kind') $raw->kind = 30024;
        if ($outcome === 'wrong-author') $raw->pubkey = str_repeat('f', 64);
        if ($outcome === 'wrong-address') $raw->tags = [['d', 'different']];
        if ($outcome === 'empty-d') $raw->tags = [['d', '']];
        if ($outcome === 'scoped') $raw->tags[] = ['h', 'members'];
        if ($outcome === 'malformed-scope') $raw->tags[] = ['h'];
        $identifier = $outcome === 'empty-d' ? '' : 'section:one';
        $repository = $this->createMock(EventRepository::class);
        $repository->expects($kind === 30023 ? self::never() : self::once())->method('findByNaddr')
            ->with($kind, $pubkey, $identifier)->willReturn(null);
        $repository->expects(self::never())->method('findById');
        $client = $this->createMock(NostrClient::class);
        $client->expects(self::once())->method('getEventByNaddr')
            ->willReturnCallback(static function (array $decoded, bool $hintOnly, bool $allowRelayListNetworkFetch, int $gatewayTimeout, int $directTimeout) use ($raw, $outcome): ?object {
                self::assertCount(4, $decoded['relays']);
                self::assertTrue($hintOnly);
                self::assertFalse($allowRelayListNetworkFetch);
                self::assertSame(10, $gatewayTimeout);
                self::assertSame(5, $directTimeout);
                return $outcome === 'missing' ? null : $raw;
            });
        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects($persisted ? self::once() : self::never())->method('projectEventFromNostrEvent')
            ->with($raw, 'wss://1.example')->willReturn($this->eventEntity($raw));
        $hub = $this->createMock(HubInterface::class);
        $hub->expects(self::never())->method('publish');
        $books = $this->createMock(BooksChapterLookup::class);
        $books->expects(self::never())->method('findLocally');
        $authorRelays = $this->createMock(UserRelayListService::class);
        $authorRelays->expects(self::never())->method('getRelaysForFetching');
        $articleProjector = $this->createMock(ArticleEventProjector::class);
        $articleProjector->expects($persisted && $kind === 30023 ? self::once() : self::never())
            ->method('projectArticleFromEvent')->with($raw, 'wss://1.example');
        $this->handler($client, $repository, $projector, $hub, $authorRelays, booksLookup: $books, articleProjector: $articleProjector)(
            new FetchEventFromRelaysMessage(
                lookupKey: EventLookupKey::forNaddr($kind, $pubkey, $identifier),
                type: 'naddr', kind: $kind, pubkey: $pubkey, identifier: $identifier,
                relays: ['wss://1.example', 'wss://2.example', 'wss://3.example', 'wss://4.example', 'wss://5.example'],
                workspaceDiscovery: true,
            ),
        );
    }

    public static function workspaceResults(): iterable
    {
        foreach ([30023, 30040, 30041] as $kind) {
            yield 'latest-' . $kind => [$kind, 'found', true];
            yield 'scoped-' . $kind => [$kind, 'scoped', false];
            yield 'malformed-scope-' . $kind => [$kind, 'malformed-scope', false];
        }
        yield 'empty identifier' => [30041, 'empty-d', true];
        foreach (['wrong-kind', 'wrong-author', 'wrong-address', 'missing'] as $outcome) {
            yield $outcome => [30040, $outcome, false];
        }
    }

    public function testWorkspaceFlagCannotFetchEventIdsOrArbitraryKinds(): void
    {
        $client = $this->createMock(NostrClient::class);
        $client->expects(self::never())->method('getEventById');
        $client->expects(self::never())->method('getEventByNaddr');
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::never())->method('findById');
        $repository->expects(self::never())->method('findByNaddr');
        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects(self::never())->method('projectEventFromNostrEvent');
        $hub = $this->createMock(HubInterface::class);
        $hub->expects(self::never())->method('publish');
        $handler = $this->handler($client, $repository, $projector, $hub, $this->createMock(UserRelayListService::class));
        $handler(new FetchEventFromRelaysMessage('unused', 'nevent', eventId: str_repeat('a', 64), workspaceDiscovery: true));
        $handler(new FetchEventFromRelaysMessage('unused', 'naddr', 30024, str_repeat('b', 64), 'private', workspaceDiscovery: true));
    }

    private function handler(
        NostrClient $nostrClient,
        EventRepository $eventRepository,
        GenericEventProjector $projector,
        HubInterface $hub,
        UserRelayListService $userRelayListService,
        ?LoggerInterface $logger = null,
        ?CacheItemPoolInterface $cache = null,
        ?BooksChapterLookup $booksLookup = null,
        ?ArticleEventProjector $articleProjector = null,
    ): FetchEventFromRelaysHandler {
        return new FetchEventFromRelaysHandler(
            $nostrClient,
            $eventRepository,
            $projector,
            $articleProjector ?? $this->createMock(ArticleEventProjector::class),
            $userRelayListService,
            $hub,
            $cache ?? $this->createMock(CacheItemPoolInterface::class),
            $logger ?? $this->createMock(LoggerInterface::class),
            $booksLookup ?? $this->createMock(BooksChapterLookup::class),
        );
    }

    private function hubExpecting(string $lookupKey, string $status, ?string $eventId = null): HubInterface
    {
        $hub = $this->createMock(HubInterface::class);
        $hub->expects(self::once())
            ->method('publish')
            ->with(self::callback(function (Update $update) use ($lookupKey, $status, $eventId): bool {
                $data = json_decode($update->getData(), true, flags: JSON_THROW_ON_ERROR);

                return $update->getTopics() === [EventLookupKey::topic($lookupKey)]
                    && $data['status'] === $status
                    && ($data['eventId'] ?? null) === $eventId;
            }))
            ->willReturn('update-id');

        return $hub;
    }

    private function rawEvent(string $eventId, int $kind, string $pubkey, string $identifier): object
    {
        return (object) [
            'id' => $eventId,
            'kind' => $kind,
            'pubkey' => $pubkey,
            'content' => '',
            'created_at' => 123,
            'tags' => $identifier === '' ? [] : [['d', $identifier]],
            'sig' => str_repeat('f', 128),
        ];
    }

    private function eventEntity(object $rawEvent): Event
    {
        $event = new Event();
        $event->setId($rawEvent->id);
        $event->setKind((int) $rawEvent->kind);
        $event->setPubkey($rawEvent->pubkey);
        $event->setContent($rawEvent->content);
        $event->setCreatedAt((int) $rawEvent->created_at);
        $event->setTags($rawEvent->tags);
        $event->setSig($rawEvent->sig);

        return $event;
    }
}
