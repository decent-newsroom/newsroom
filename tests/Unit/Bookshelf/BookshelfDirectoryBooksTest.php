<?php

declare(strict_types=1);

namespace App\Tests\Unit\Bookshelf;

use App\Bookshelf\BookshelfDirectoryBooks;
use App\Bookshelf\BookshelfRelayBookLoader;
use App\Controller\Bookshelf\MyBooksController;
use App\Entity\Event;
use App\Entity\User;
use App\Repository\EventRepository;
use App\Repository\HiddenCoordinateRepository;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\NostrNip19Service;
use App\Service\Reader\ContentAuthorAccessPolicy;
use DecentNewsroom\BookshelfBundle\Contract\DirectoryEventStoreInterface;
use DecentNewsroom\BookshelfBundle\Service\Bookshelf\BookshelfDirectoryService;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Exception\MercuryUnavailableException;
use DecentNewsroom\BookshelfBundle\Service\Mercury\MercuryApiClientInterface;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Model\MercuryEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Twig\Environment;

final class BookshelfDirectoryBooksTest extends TestCase
{
    public function testItUsesOnlyApiMissesInOneDatabaseReadWithoutRelayWork(): void
    {
        $firstAuthor = str_repeat('a', 64);
        $secondAuthor = str_repeat('b', 64);
        $pin = str_repeat('e', 64);
        $exactId = str_repeat('f', 64);
        $references = $this->references([
            ['a', '30040:' . $firstAuthor . ':indexed'],
            ['a', '30040:' . $firstAuthor . ':missing'],
            ['a', '30040:' . $firstAuthor . ':pinned', 'wss://hint.example', $pin],
            ['a', '30040:' . $secondAuthor . ':local:book', 'wss://hint.example'],
            ['e', $exactId, 'wss://hint.example'],
        ]);
        $booksApi = $this->createMock(MercuryApiClientInterface::class);
        $booksApi->expects(self::once())->method('getPublicationEventsByIds')->with([$pin, $exactId])
            ->willReturn([$this->event('e', $secondAuthor, 'wrong-coordinate')]);
        $booksApi->expects(self::once())->method('getPublicationsByAuthors')
            ->with([$firstAuthor, $secondAuthor], 6, ['indexed', 'missing', 'local:book'])
            ->willReturn([
                $this->event('2', $firstAuthor, 'indexed'),
                $this->event('1', $firstAuthor, 'indexed'),
                $this->event('3', $firstAuthor, 'local:book'),
            ]);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findPublicationIndexTargets')->with([
            '30040:' . $firstAuthor . ':missing',
            '30040:' . $secondAuthor . ':local:book',
        ], [$pin, $exactId])->willReturn([
            'eventIds' => [
                $pin => $this->localEvent($this->event('e', $secondAuthor, 'wrong-coordinate')),
                $exactId => $this->localEvent($this->event('f', $secondAuthor, 'exact')),
            ],
            'coordinates' => [
                '30040:' . $secondAuthor . ':local:book' => $this->localEvent($this->event('5', $secondAuthor, 'local:book')),
            ],
        ]);

        $result = $this->service($booksApi, $events)->resolve($references);

        self::assertSame(['indexed', 'local:book', 'exact'], array_column($result['books'], 'title'));
        self::assertSame(['1', '5', 'f'], array_map(static fn (array $book): string => $book['id'][0], $result['books']));
        self::assertSame('wss://hint.example', $result['books'][1]['relay']);
        self::assertSame(2, $result['missing']);
        self::assertTrue($result['available']);
    }

    public function testItRetainsPartialHitsWhenTheProvidersFail(): void
    {
        $author = str_repeat('a', 64);
        $event = $this->event('b', $author, 'indexed');
        $booksApi = $this->createMock(MercuryApiClientInterface::class);
        $booksApi->expects(self::once())->method('getPublicationEventsByIds')->with([$event->id])->willReturn([$event]);
        $booksApi->expects(self::once())->method('getPublicationsByAuthors')->willThrowException(new MercuryUnavailableException('offline'));
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findPublicationIndexTargets')->with(['30040:' . $author . ':missing'], [])
            ->willThrowException(new \RuntimeException('database offline'));

        $result = $this->service($booksApi, $events)->resolve($this->references([
            ['e', $event->id], ['a', '30040:' . $author . ':missing'],
        ]));

        self::assertSame([$event->id], array_column($result['books'], 'id'));
        self::assertSame(1, $result['missing']);
        self::assertTrue($result['available']);
    }

    /** @dataProvider availabilityCases */
    public function testMissesAndOutagesRemainDistinctWithoutRelayWork(bool $apiFails, bool $databaseFails, bool $localHit, bool $available): void
    {
        $author = str_repeat('a', 64);
        $coordinate = '30040:' . $author . ':local';
        $api = $this->createMock(MercuryApiClientInterface::class);
        $lookup = $api->expects(self::once())->method('getPublicationsByAuthors')->with([$author], 1, ['local']);
        if ($apiFails) {
            $lookup->willThrowException(new MercuryUnavailableException('offline'));
        } else {
            $lookup->willReturn([]);
        }
        $api->expects(self::never())->method('getPublicationEventsByIds');
        $events = $this->createMock(EventRepository::class);
        $lookup = $events->expects(self::once())->method('findPublicationIndexTargets')->with([$coordinate], []);
        if ($databaseFails) {
            $lookup->willThrowException(new \RuntimeException('database offline'));
        } else {
            $lookup->willReturn([
                'eventIds' => [],
                'coordinates' => $localHit ? [$coordinate => $this->localEvent($this->event('b', $author, 'local'))] : [],
            ]);
        }

        $result = $this->service($api, $events)->resolve($this->references([['a', $coordinate]]));

        self::assertSame($available, $result['available']);
        self::assertSame($localHit ? 0 : 1, $result['missing']);
        self::assertSame($localHit ? ['local'] : [], array_column($result['books'], 'title'));
    }

    public function availabilityCases(): iterable
    {
        yield 'healthy absence' => [false, false, false, true];
        yield 'API outage and DB absence' => [true, false, false, false];
        yield 'API outage and DB hit' => [true, false, true, true];
        yield 'DB outage after API miss' => [false, true, false, false];
        yield 'both unavailable' => [true, true, false, false];
    }

    public function testExactPinsNeverUpgradeAndDuplicateOccurrencesStillCountInSignedOrder(): void
    {
        $author = str_repeat('a', 64);
        $coordinate = '30040:' . $author . ':edition';
        $old = $this->event('b', $author, 'edition');
        $new = new MercuryEvent(str_repeat('c', 64), $author, 30040, 30, '', '', $old->tags);
        $other = $this->event('d', $author, 'other');
        $coldPin = str_repeat('f', 64);
        $api = $this->createStub(MercuryApiClientInterface::class);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findPublicationIndexTargets')
            ->with(['30040:' . $author . ':other', $coordinate], [$old->id, $coldPin])
            ->willReturn([
                'eventIds' => [$old->id => $this->localEvent($old)],
                'coordinates' => [$coordinate => $this->localEvent($new), '30040:' . $author . ':other' => $this->localEvent($other)],
            ]);

        $tags = [
            ['a', '30040:' . $author . ':other'],
            ['a', $coordinate, '', $old->id],
            ['a', $coordinate],
            ['e', $old->id],
            ['a', $coordinate, '', $coldPin],
            ['a', '30040:' . $author . ':mismatch', '', $old->id],
        ];
        $references = array_merge(...array_map(fn (array $tag): array => $this->references([$tag]), $tags));
        $result = $this->service($api, $events)->resolve($references);

        self::assertSame([$other->id, $old->id], array_column($result['books'], 'id'));
        self::assertSame(2, $result['missing']);
        self::assertTrue($result['available']);
    }

    public function testLocalCandidatesRequireValidEventShapePublicScopeAndBookContents(): void
    {
        $author = str_repeat('a', 64);
        $valid = $this->event('1', $author, 'valid');
        $scoped = new MercuryEvent(str_repeat('2', 64), $author, 30040, 20, '', '', [...$valid->tags, ['h', 'private']]);
        $wrongKind = new MercuryEvent(str_repeat('3', 64), $author, 30041, 20, '', '', $valid->tags);
        $invalid = new MercuryEvent('not-an-event-id', $author, 30040, 20, '', '', $valid->tags);
        $empty = new MercuryEvent(str_repeat('4', 64), $author, 30040, 20, '', '', [['d', 'empty']]);
        $missingIdentifier = new MercuryEvent(str_repeat('5', 64), $author, 30040, 20, '', '', [['title', 'no d']]);
        $events = $this->createStub(EventRepository::class);
        $events->method('findPublicationIndexTargets')->willReturn([
            'coordinates' => [],
            'eventIds' => array_map($this->localEvent(...), [$valid, $scoped, $wrongKind, $invalid, $empty, $missingIdentifier]),
        ]);

        $result = $this->service($this->createStub(MercuryApiClientInterface::class), $events)->resolve($this->references([
            ['e', $valid->id], ['e', $scoped->id], ['e', $wrongKind->id], ['e', $empty->id], ['e', $missingIdentifier->id],
        ]));

        self::assertSame([$valid->id], array_column($result['books'], 'id'));
        self::assertSame(4, $result['missing']);
        self::assertTrue($result['available']);
    }

    public function testSuppressionAndHiddenCoordinatesExcludeCardsAndCountAsMissing(): void
    {
        $author = str_repeat('a', 64);
        $suppressedAuthor = str_repeat('b', 64);
        $public = $this->event('1', $author, 'public');
        $hiddenBook = $this->event('2', $author, ' hidden ');
        $suppressed = $this->event('3', $suppressedAuthor, 'suppressed');
        $api = $this->createStub(MercuryApiClientInterface::class);
        $api->method('getPublicationEventsByIds')->willReturn([$public, $hiddenBook]);
        $events = $this->createStub(EventRepository::class);
        $events->method('findPublicationIndexTargets')->willReturn([
            'coordinates' => [], 'eventIds' => [$suppressed->id => $this->localEvent($suppressed)],
        ]);
        $authors = $this->createMock(ContentAuthorAccessPolicy::class);
        $authors->expects(self::once())->method('suppressedPubkeys')->with([$author, $suppressedAuthor])->willReturn([$suppressedAuthor]);
        $hidden = $this->createMock(HiddenCoordinateRepository::class);
        $hidden->expects(self::once())->method('findHiddenCoordinates')->with([
            '30040:' . $author . ':public', '30040:' . $author . ': hidden ', '30040:' . $suppressedAuthor . ':suppressed',
        ])->willReturn(['30040:' . $author . ': hidden ']);

        $result = $this->service($api, $events, $authors, $hidden)->resolve($this->references([
            ['e', $public->id], ['e', $hiddenBook->id], ['e', $suppressed->id],
        ]));

        self::assertSame([$public->id], array_column($result['books'], 'id'));
        self::assertSame(2, $result['missing']);
    }

    public function testEmptyPageDoesNotReadProvidersOrDatabase(): void
    {
        $api = $this->createMock(MercuryApiClientInterface::class);
        $api->expects(self::never())->method('getPublicationEventsByIds');
        $api->expects(self::never())->method('getPublicationsByAuthors');
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::never())->method('findPublicationIndexTargets');

        self::assertSame(['books' => [], 'missing' => 0, 'available' => true], $this->service($api, $events)->resolve([]));
    }

    public function testControllerResolvesOnlyTheRequestedPageAndPreservesAllEditableTags(): void
    {
        $owner = str_repeat('a', 64);
        $identifier = BookshelfDirectoryService::IDENTIFIER;
        $ids = array_map(static fn (int $position): string => sprintf('%064x', $position), range(1, 12));
        $tags = [['d', $identifier], ...array_map(static fn (string $id): array => ['e', $id], $ids)];
        $directory = new Event();
        $directory->setDTag($identifier);
        $directory->setTags($tags);
        $store = $this->createMock(DirectoryEventStoreInterface::class);
        $store->expects(self::once())->method('findAllByPubkeyAndKind')->with($owner, 30045, 50)->willReturn([$directory]);
        $booksApi = $this->createMock(MercuryApiClientInterface::class);
        $booksApi->expects(self::once())->method('getPublicationEventsByIds')->with(array_slice($ids, 10))->willReturn([]);
        $booksApi->expects(self::never())->method('getPublicationsByAuthors');
        $user = new User();
        $user->setNpub((new NostrNip19Service())->encodeNpub($owner));
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_USER']));

        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())->method('render')->with('@Bookshelf/bookshelf/my_books.html.twig', self::callback(
            static function (array $parameters) use ($tags): bool {
                self::assertSame($tags, $parameters['directoryTags']);
                self::assertSame(12, $parameters['referenceCount']);
                self::assertSame(2, $parameters['missingBookCount']);
                self::assertSame(2, $parameters['page']);
                self::assertTrue($parameters['hasPrevious']);
                self::assertFalse($parameters['hasNext']);

                return true;
            },
        ))->willReturn('My Books page');
        $container = new Container();
        $container->set('security.token_storage', $tokenStorage);
        $container->set('twig', $twig);
        $controller = new MyBooksController();
        $controller->setContainer($container);
        $response = $controller->index(new Request(['page' => '2']), new BookshelfDirectoryService($store), $this->service($booksApi));

        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    private function service(
        MercuryApiClientInterface $primary,
        ?EventRepository $events = null,
        ?ContentAuthorAccessPolicy $authors = null,
        ?HiddenCoordinateRepository $hidden = null,
    ): BookshelfDirectoryBooks {
        if ($events === null) {
            $events = $this->createStub(EventRepository::class);
            $events->method('findPublicationIndexTargets')->willReturn(['coordinates' => [], 'eventIds' => []]);
        }
        $logger = new NullLogger();
        $nostr = $this->createMock(NostrClient::class);
        $nostr->expects(self::never())->method('getEventsByIds');
        $nostr->expects(self::never())->method('getEventsByCoordinates');
        $nostr->expects(self::never())->method('getLocalEvents');

        return new BookshelfDirectoryBooks(
            $primary, $events, new BookshelfRelayBookLoader($nostr, $logger), $logger,
            $authors ?? $this->createStub(ContentAuthorAccessPolicy::class),
            $hidden ?? $this->createStub(HiddenCoordinateRepository::class),
        );
    }

    private function localEvent(MercuryEvent $event): Event
    {
        $local = new Event();
        $local->setId($event->id);
        $local->setPubkey($event->pubkey);
        $local->setKind($event->kind);
        $local->setCreatedAt($event->createdAt);
        $local->setContent($event->content);
        $local->setSig($event->sig);
        $local->setTags($event->tags);

        return $local;
    }

    /** @param list<list<string>> $tags @return list<array{type: 'a'|'e', coordinate: ?string, relay: ?string, eventId: ?string, pubkey: ?string}> */
    private function references(array $tags): array
    {
        return new BookshelfDirectoryService($this->createStub(DirectoryEventStoreInterface::class))->extractBookReferences($tags);
    }

    private function event(string $id, string $author, string $identifier): MercuryEvent
    {
        return new MercuryEvent(str_repeat($id, 64), $author, 30040, 20, '', '', [
            ['d', $identifier], ['title', $identifier], ['a', '30041:' . $author . ':chapter'],
        ]);
    }
}
