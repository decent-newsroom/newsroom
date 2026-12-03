<?php

declare(strict_types=1);

namespace App\Tests\Unit\Bookshelf;

use App\Bookshelf\BookshelfIndex;
use App\Bookshelf\BookshelfReaderContents;
use App\Entity\Event;
use App\Repository\EventRepository;
use App\Repository\HiddenCoordinateRepository;
use App\Service\Nostr\NostrClient;
use App\Service\Reader\ContentAuthorAccessPolicy;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Model\MercuryEvent;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class BookshelfReaderCacheTest extends TestCase
{
    public function testChapterLookupsPreserveOccurrencesWithoutCachingEvents(): void
    {
        $pool = $this->readOnlyPool();
        $pubkey = str_repeat('a', 64);
        $chapter = $this->event('c', 30041, 'chapter', [], 'Latest');
        $pinned = $this->event('d', 30041, 'chapter', [], 'Pinned');
        $root = $this->event('b', 30040, 'book', [
            ['a', "30041:$pubkey:chapter"],
            ['a', "30041:$pubkey:chapter", '', $pinned->id],
            ['a', "30041:$pubkey:chapter"],
            ['a', "30041:$pubkey:missing"],
        ], 'Introduction');
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::once())->method('getEvent')->with($root->id)->willReturn($root);
        $api->expects(self::once())->method('getEventsByIds')->with([$pinned->id])->willReturn([$pinned]);
        $api->expects(self::once())->method('getChapterRevisions')->with([
            ['pubkey' => $pubkey, 'identifier' => 'chapter'],
            ['pubkey' => $pubkey, 'identifier' => 'missing'],
        ])->willReturn([$chapter]);
        $reader = $this->reader($pool, $api);
        $source = $reader->source($root->id);
        self::assertNotNull($source);
        self::assertNotNull($reader->indexAtPath($source, []));
        self::assertCount(4, $reader->outline($source)['entries']);
        $entries = $reader->level($source)['entries'];
        self::assertSame([1, 2, 3, 4], array_column($entries, 'position'));
        self::assertSame([$chapter->id, $pinned->id, $chapter->id, null], array_column($entries, 'id'));
        self::assertSame([true, true, true, false], array_column($entries, 'available'));
    }

    public function testPinnedChapterUsesElasticsearchWithALocalRoot(): void
    {
        $pool = $this->readOnlyPool();
        $pubkey = str_repeat('a', 64);
        $chapter = $this->event('c', 30041, 'chapter', [], 'Indexed');
        $root = $this->event('b', 30040, 'book', [['a', "30041:$pubkey:chapter", '', $chapter->id]]);
        $rootEntity = $this->entity($root);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findByIds')->with([$root->id])->willReturn([$root->id => $rootEntity]);
        $events->expects(self::never())->method('findPublicationIndexTargets');
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::never())->method('getEvent');
        $api->expects(self::once())->method('getEventsByIds')->with([$chapter->id])->willReturn([$chapter]);
        $reader = $this->reader($pool, $api, events: $events);
        $source = $reader->source($root->id);
        self::assertNotNull($source);
        self::assertSame($chapter->id, $reader->chapter($source, 1)['id']);
    }

    public function testWarmRootOutlineAndReferencesAreReadWithoutLookup(): void
    {
        $cache = new ArrayAdapter();
        $root = $this->event('b', 30040, 'book', [['a', '30041:' . str_repeat('a', 64) . ':chapter']]);
        $outline = ['entries' => [['position' => 1, 'title' => 'cached']], 'hasNext' => false, 'truncated' => false];
        $this->seed($cache, 'event:' . $root->id, $root->toArray());
        $this->seed($cache, 'outline:' . $root->id, $outline);
        $this->seed($cache, 'references:' . $root->id, [['kind' => 30040]]);
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::never())->method('getEvent');
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::never())->method('findByIds');
        $reader = $this->reader($cache, $api, events: $events);
        $source = $reader->source($root->id);
        self::assertEquals((object) $root->toArray(), $source);
        self::assertSame($outline, $reader->outline($source));
        self::assertTrue($reader->hasNestedIndexes($source));
    }

    public function testChapterVisibilityIsRecheckedBeforeEachElasticsearchLookup(): void
    {
        $cache = new ArrayAdapter();
        $chapter = $this->event('c', 30041, 'chapter', [], 'Indexed chapter');
        $pubkey = str_repeat('a', 64);
        $root = (object) $this->event('b', 30040, 'book', [
            ['a', "30041:$pubkey:chapter"],
            ['a', "30041:$pubkey:chapter", '', $chapter->id],
        ])->toArray();
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::once())->method('getChapterRevisions')
            ->with([['pubkey' => $pubkey, 'identifier' => 'chapter']])->willReturn([$chapter]);
        $api->expects(self::once())->method('getEventsByIds')->with([$chapter->id])->willReturn([$chapter]);
        $hidden = $this->createMock(HiddenCoordinateRepository::class);
        $blocked = false;
        $hidden->method('findHiddenCoordinates')->willReturnCallback(
            static function (array $coordinates) use (&$blocked): array {
                return $blocked ? $coordinates : [];
            },
        );
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::never())->method('findPublicationIndexTargets');
        $second = $this->reader($cache, $api, events: $events, hidden: $hidden);
        self::assertSame($chapter->id, $second->chapter($root, 1)['id']);
        self::assertSame($chapter->id, $second->chapter($root, 2)['id']);
        $blocked = true;
        self::assertNull($second->chapter($root, 1));
        self::assertNull($second->chapter($root, 2));
    }

    public function testElasticsearchMissesDoNotUseLegacyChapterEventCache(): void
    {
        $cache = new ArrayAdapter();
        $chapter = $this->event('c', 30041, 'chapter', [], 'Cached');
        $coordinate = '30041:' . str_repeat('a', 64) . ':chapter';
        $root = (object) $this->event('b', 30040, 'book', [
            ['a', $coordinate],
            ['a', $coordinate, '', $chapter->id],
        ])->toArray();
        $this->seed($cache, 'coordinate:' . $coordinate, $chapter->toArray());
        $this->seed($cache, 'event:' . $chapter->id, $chapter->toArray());
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::once())->method('getChapterRevisions')->willReturn([]);
        $api->expects(self::once())->method('getEventsByIds')->with([$chapter->id])->willReturn([]);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::never())->method('findPublicationIndexTargets');
        $reader = $this->reader($cache, $api, events: $events);
        self::assertSame([false, false], array_column($reader->level($root)['entries'], 'available'));
    }

    public function testWarmPinNeverUsesCoordinateCacheOrMismatchedExactEvent(): void
    {
        $cache = new ArrayAdapter();
        $pubkey = str_repeat('a', 64);
        $latest = $this->event('c', 30041, 'chapter', [], 'Latest');
        $wrongCoordinate = $this->event('d', 30041, 'other', [], 'Wrong');
        $root = (object) $this->event('b', 30040, 'book', [
            ['a', "30041:$pubkey:chapter", '', $wrongCoordinate->id],
        ])->toArray();
        $this->seed($cache, "coordinate:30041:$pubkey:chapter", $latest->toArray());
        $this->seed($cache, 'event:' . $wrongCoordinate->id, $wrongCoordinate->toArray());
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::never())->method('getChapterRevisions');
        $api->expects(self::once())->method('getEventsByIds')->with([$wrongCoordinate->id])->willReturn([$wrongCoordinate]);
        self::assertNull($this->reader($cache, $api)->chapter($root, 1));
    }

    public function testCachedExactSourceStillHonorsNewHiddenCoordinate(): void
    {
        $cache = new ArrayAdapter();
        $root = $this->event('b', 30040, 'book');
        $this->seed($cache, 'event:' . $root->id, $root->toArray());
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::never())->method('getEvent');
        $warm = $this->reader($cache, $api);
        $source = $warm->source($root->id);
        self::assertNotNull($warm->indexAtPath($source, []));

        $hidden = $this->createStub(HiddenCoordinateRepository::class);
        $hidden->method('findHiddenCoordinates')->with(['30040:' . $root->pubkey . ':book'])
            ->willReturn(['30040:' . $root->pubkey . ':book']);
        $reader = $this->reader($cache, $api, hidden: $hidden);
        self::assertNotNull($reader->source($root->id));
        self::assertNull($reader->indexAtPath($reader->source($root->id), []));
    }

    public function testMissingChaptersRemainRetryableInsteadOfCachingUnavailableResults(): void
    {
        $cache = new ArrayAdapter();
        $chapter = $this->event('c', 30041, 'chapter', [], 'Arrived later');
        $coordinate = '30041:' . str_repeat('a', 64) . ':chapter';
        $root = (object) $this->event('b', 30040, 'book', [['a', $coordinate]])->toArray();
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::exactly(2))->method('getChapterRevisions')->willReturnOnConsecutiveCalls([], [$chapter]);
        $nostr = $this->createMock(NostrClient::class);
        $nostr->expects(self::never())->method('getLocalEvents');
        $events = $this->createStub(EventRepository::class);
        $reader = new BookshelfReaderContents(
            $events,
            $this->createStub(ContentAuthorAccessPolicy::class),
            $this->createStub(HiddenCoordinateRepository::class), $this->createStub(LoggerInterface::class), $api, $cache,
        );
        self::assertNull($reader->chapter($root, 1));
        self::assertSame('Arrived later', $reader->chapter($root, 1)['content']);
    }

    public function testRenderedBodyIsReusedAcrossReadersForTheSameEventAndContent(): void
    {
        $cache = new ArrayAdapter();
        $api = $this->createStub(BookshelfIndex::class);
        $id = str_repeat('c', 64);
        $calls = 0;
        $render = static function () use (&$calls): string {
            ++$calls;
            return '<p>Body</p>';
        };
        self::assertSame('<p>Body</p>', $this->reader($cache, $api)->renderedBody($id, 'Body', $render));
        self::assertSame('<p>Body</p>', $this->reader($cache, $api)->renderedBody($id, 'Body', $render));
        self::assertSame(1, $calls);
        $this->reader($cache, $api)->renderedBody(str_repeat('d', 64), 'Body', $render);
        $this->reader($cache, $api)->renderedBody($id, 'Different', $render);
        $this->reader($cache, $api)->renderedBody($id, 'Different', $render);
        self::assertSame(3, $calls);
    }

    public function testBodyCacheFailuresStillReturnTheConvertedHtml(): void
    {
        $cache = $this->createMock(CacheItemPoolInterface::class);
        $failure = new class('Cache unavailable') extends \RuntimeException implements CacheException {};
        $cache->expects(self::exactly(2))->method('getItem')
            ->willReturnOnConsecutiveCalls($this->returnCallback(static fn () => throw $failure), (new ArrayAdapter())->getItem('body'));
        $cache->expects(self::once())->method('save')->willThrowException($failure);
        $reader = $this->reader($cache, $this->createStub(BookshelfIndex::class));
        $calls = 0;
        $render = static function () use (&$calls): string {
            ++$calls;
            return '<p>Body</p>';
        };

        self::assertSame('<p>Body</p>', $reader->renderedBody(str_repeat('c', 64), 'Body', $render));
        self::assertSame('<p>Body</p>', $reader->renderedBody(str_repeat('c', 64), 'Body', $render));
        self::assertSame(2, $calls);
    }

    public function testConversionFailuresAreNotCached(): void
    {
        $reader = $this->reader(new ArrayAdapter(), $this->createStub(BookshelfIndex::class));
        try {
            $reader->renderedBody(str_repeat('c', 64), 'Body', static fn (): string => throw new \RuntimeException('failed'));
            self::fail('Conversion error was swallowed.');
        } catch (\RuntimeException $exception) {
            self::assertSame('failed', $exception->getMessage());
        }
        self::assertSame('Recovered', $reader->renderedBody(str_repeat('c', 64), 'Body', static fn (): string => 'Recovered'));
        self::assertSame('Recovered', $reader->renderedBody(str_repeat('c', 64), 'Body', static fn (): string => throw new \RuntimeException('Expected cached HTML')));
    }

    private function reader(
        CacheItemPoolInterface $cache,
        BookshelfIndex $api,
        ?EventRepository $events = null,
        ?HiddenCoordinateRepository $hidden = null,
    ): BookshelfReaderContents {
        if ($events === null) {
            $events = $this->createStub(EventRepository::class);
            $events->method('findByIds')->willReturn([]);
        }
        $nostr = $this->createMock(NostrClient::class);
        $nostr->expects(self::never())->method('getEventsByIds');
        $nostr->expects(self::never())->method('getEventsByCoordinates');
        $nostr->expects(self::never())->method('getLocalEvents');

        return new BookshelfReaderContents(
            $events, $this->createStub(ContentAuthorAccessPolicy::class),
            $hidden ?? $this->createStub(HiddenCoordinateRepository::class),
            $this->createStub(LoggerInterface::class), $api, $cache,
        );
    }

    private function seed(ArrayAdapter $cache, string $key, mixed $value): void
    {
        $item = $cache->getItem('bookshelf_reader_v1_' . hash('sha256', $key));
        $item->set($value);
        self::assertTrue($cache->save($item));
    }

    private function readOnlyPool(): CacheItemPoolInterface
    {
        $storage = new ArrayAdapter();
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturnCallback($storage->getItem(...));
        foreach (['save', 'saveDeferred', 'commit', 'deleteItem', 'deleteItems', 'clear'] as $method) {
            $pool->expects(self::never())->method($method);
        }

        return $pool;
    }

    private function entity(MercuryEvent $event): Event
    {
        $entity = new Event();
        $entity->setId($event->id);
        $entity->setPubkey($event->pubkey);
        $entity->setKind($event->kind);
        $entity->setCreatedAt($event->createdAt);
        $entity->setTags($event->tags);
        $entity->setContent($event->content);

        return $entity;
    }

    /** @param list<list<string>> $tags */
    private function event(string $id, int $kind, string $identifier, array $tags = [], string $content = ''): MercuryEvent
    {
        return new MercuryEvent(str_repeat($id, 64), str_repeat('a', 64), $kind, 1, $content, '', [['d', $identifier], ...$tags]);
    }
}
