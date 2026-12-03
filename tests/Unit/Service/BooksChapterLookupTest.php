<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Bookshelf\BookshelfIndex;
use App\Service\BooksChapterLookup;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class BooksChapterLookupTest extends TestCase
{
    public function testCachedOnlyLookupNeverRequestsOrWritesAndValidatesIdentity(): void
    {
        $pubkey = str_repeat('a', 64);
        $pool = new ArrayAdapter();
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects(self::never())->method('request');
        $lookup = new BooksChapterLookup($httpClient, 'https://books.example', $pool, new NullLogger(), $this->createStub(BookshelfIndex::class));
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
        $wrong = $this->event($pubkey, 'other', 'Wrong');
        $chapter = $this->event($pubkey, 'intro', 'From Books API');
        $response = $this->response(200, [$wrong, $chapter]);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects(self::once())->method('request')
            ->with('POST', 'https://books.example/books/api/events/filter', self::callback(
                static fn (array $options): bool => $options['json'] === [
                    'authors' => [$pubkey],
                    'kinds' => [30041],
                    '#d' => ['intro'],
                    'limit' => 10,
                ],
            ))
            ->willReturn($response);

        $lookup = new BooksChapterLookup($httpClient, 'https://books.example/', new ArrayAdapter(), new NullLogger(), $this->createStub(BookshelfIndex::class));
        $first = $lookup->find($pubkey, 'intro');
        $second = $lookup->find($pubkey, 'intro');

        self::assertNotNull($first);
        self::assertSame('From Books API', $first->getTitle());
        self::assertSame('intro', $first->getDTag());
        self::assertSame($chapter['id'], $first->getId());
        self::assertNotSame($first, $second);
        self::assertSame($first->getId(), $second?->getId());
    }

    public function testMismatchedResponseIsNotHydrated(): void
    {
        $pubkey = str_repeat('b', 64);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('request')->willReturn($this->response(200, [
            $this->event(str_repeat('c', 64), 'intro', 'Wrong author'),
            $this->event($pubkey, 'other', 'Wrong chapter'),
        ]));

        $lookup = new BooksChapterLookup($httpClient, 'https://books.example', new ArrayAdapter(), new NullLogger(), $this->createStub(BookshelfIndex::class));
        self::assertNull($lookup->find($pubkey, 'intro'));
    }

    public function testApiFailureReturnsNull(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects(self::once())->method('request')->willReturn($this->response(503, []));
        $lookup = new BooksChapterLookup($httpClient, 'https://books.example', new ArrayAdapter(), new NullLogger(), $this->createStub(BookshelfIndex::class));

        self::assertNull($lookup->find(str_repeat('d', 64), 'intro'));
        self::assertNull($lookup->find(str_repeat('c', 64), 'another-chapter'));
    }

    public function testPassiveApiReadDoesNotPopulateSharedCache(): void
    {
        $pubkey = str_repeat('a', 64);
        $cache = new ArrayAdapter();
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects(self::exactly(2))->method('request')->willReturnOnConsecutiveCalls(
            $this->response(200, [$this->event($pubkey, 'intro', 'Chapter')]),
            $this->response(503, []),
        );
        $lookup = new BooksChapterLookup($httpClient, 'https://books.example', $cache, new NullLogger(), $this->createStub(BookshelfIndex::class));

        self::assertSame('Chapter', $lookup->find($pubkey, 'intro', false)?->getTitle());
        self::assertFalse($cache->getItem('books_chapter_' . hash('sha256', $pubkey . ':intro'))->isHit());
        self::assertNull($lookup->find($pubkey, 'missing', false));
        self::assertFalse($cache->getItem('books_chapter_api_unavailable')->isHit());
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

    /** @param list<array<string, mixed>> $events */
    private function response(int $status, array $events): ResponseInterface
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('toArray')->with(false)->willReturn($events);

        return $response;
    }
}
