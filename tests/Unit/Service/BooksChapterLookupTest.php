<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Bookshelf\BookshelfIndex;
use App\Service\BooksChapterLookup;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Exception\MercuryUnavailableException;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Model\MercuryEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class BooksChapterLookupTest extends TestCase
{
    public function testCachedOnlyLookupNeverRequestsOrWritesAndValidatesIdentity(): void
    {
        $pubkey = str_repeat('a', 64);
        $pool = new ArrayAdapter();
        $index = $this->createMock(BookshelfIndex::class);
        $index->expects(self::never())->method('getChaptersByAuthors');
        $lookup = new BooksChapterLookup($pool, new NullLogger(), $index);
        $key = 'books_chapter_' . hash('sha256', $pubkey . ':intro');
        self::assertNull($lookup->findCached($pubkey, 'intro'));
        self::assertFalse($pool->getItem($key)->isHit());

        $item = $pool->getItem($key);
        $item->set($this->event($pubkey, 'intro', 'Cached chapter'));
        $pool->save($item);
        self::assertSame('Cached chapter', $lookup->findCached(strtoupper($pubkey), 'intro')?->getTitle());

        $item->set($this->event(str_repeat('b', 64), 'intro', 'Wrong author'));
        $pool->save($item);
        self::assertNull($lookup->findCached($pubkey, 'intro'));
        self::assertSame(str_repeat('b', 64), $pool->getItem($key)->get()['pubkey']);
        self::assertNull($lookup->findCached('invalid', 'intro'));
    }

    public function testHydratesExactChapterAndCachesItWithoutPersisting(): void
    {
        $pubkey = str_repeat('a', 64);
        $wrong = MercuryEvent::fromArray($this->event($pubkey, 'other', 'Wrong'));
        $chapter = MercuryEvent::fromArray($this->event($pubkey, 'intro', 'Indexed chapter'));
        $index = $this->createMock(BookshelfIndex::class);
        $index->expects(self::once())->method('getChaptersByAuthors')
            ->with([$pubkey], 10, ['intro'])->willReturn([$wrong, $chapter]);

        $lookup = new BooksChapterLookup(new ArrayAdapter(), new NullLogger(), $index);
        $first = $lookup->findLocally($pubkey, 'intro', cacheResult: true);
        $second = $lookup->findCached($pubkey, 'intro');

        self::assertNotNull($first);
        self::assertSame('Indexed chapter', $first->getTitle());
        self::assertSame('intro', $first->getDTag());
        self::assertSame($chapter->id, $first->getId());
        self::assertNotSame($first, $second);
        self::assertSame($first->getId(), $second?->getId());
    }

    public function testMismatchedResponseIsNotHydrated(): void
    {
        $pubkey = str_repeat('b', 64);
        $index = $this->createMock(BookshelfIndex::class);
        $index->expects(self::once())->method('getChaptersByAuthors')->willReturn([
            MercuryEvent::fromArray($this->event(str_repeat('c', 64), 'intro', 'Wrong author')),
            MercuryEvent::fromArray($this->event($pubkey, 'other', 'Wrong chapter')),
        ]);

        $lookup = new BooksChapterLookup(new ArrayAdapter(), new NullLogger(), $index);
        self::assertNull($lookup->findLocally($pubkey, 'intro', cacheResult: true));
        self::assertNull($lookup->findCached($pubkey, 'intro'));
    }

    public function testIndexFailureLeavesLookupRetryable(): void
    {
        $pubkey = str_repeat('d', 64);
        $chapter = MercuryEvent::fromArray($this->event($pubkey, 'intro', 'Chapter'));
        $index = $this->createMock(BookshelfIndex::class);
        $index->expects(self::exactly(2))->method('getChaptersByAuthors')->willReturnOnConsecutiveCalls(
            self::throwException(new MercuryUnavailableException('offline')),
            [$chapter],
        );
        $lookup = new BooksChapterLookup(new ArrayAdapter(), new NullLogger(), $index);

        self::assertNull($lookup->findLocally($pubkey, 'intro', cacheResult: true));
        self::assertSame($chapter->id, $lookup->findLocally($pubkey, 'intro', cacheResult: true)?->getId());
    }

    public function testPassiveIndexReadDoesNotPopulateSharedCache(): void
    {
        $pubkey = str_repeat('a', 64);
        $cache = new ArrayAdapter();
        $index = $this->createMock(BookshelfIndex::class);
        $index->expects(self::exactly(2))->method('getChaptersByAuthors')->willReturnOnConsecutiveCalls(
            [MercuryEvent::fromArray($this->event($pubkey, 'intro', 'Chapter'))],
            [],
        );
        $lookup = new BooksChapterLookup($cache, new NullLogger(), $index);

        self::assertSame('Chapter', $lookup->findLocally($pubkey, 'intro')?->getTitle());
        self::assertFalse($cache->getItem('books_chapter_' . hash('sha256', $pubkey . ':intro'))->isHit());
        self::assertNull($lookup->findLocally($pubkey, 'missing'));
        self::assertFalse($cache->getItem('books_chapter_' . hash('sha256', $pubkey . ':missing'))->isHit());
    }

    /** @return array<string, mixed> */
    private function event(string $pubkey, string $identifier, string $title): array
    {
        return [
            'id' => str_repeat('e', 64),
            'kind' => 30041,
            'pubkey' => $pubkey,
            'content' => '= ' . $title,
            'created_at' => 123,
            'tags' => [['d', $identifier], ['title', $title]],
            'sig' => str_repeat('f', 128),
        ];
    }

}
