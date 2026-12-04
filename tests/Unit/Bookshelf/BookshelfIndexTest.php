<?php

declare(strict_types=1);

namespace App\Tests\Unit\Bookshelf;

use App\Api\Books\Elasticsearch\BooksIndex;
use App\Api\Books\Elasticsearch\EventQueryBuilder;
use App\Api\Books\Elasticsearch\PublicationQueryBuilder;
use App\Api\Books\Presenter\NostrEventPresenter;
use App\Bookshelf\BookshelfIndex;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Exception\MercuryUnavailableException;
use Elastica\Client;
use Elastica\Index;
use Elastica\Result;
use Elastica\ResultSet;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class BookshelfIndexTest extends TestCase
{
    public function testChapterReadQueriesConfiguredIndexForExactAuthorAndIdentifier(): void
    {
        $id = str_repeat('a', 64);
        $author = str_repeat('b', 64);
        $resultSet = $this->createStub(ResultSet::class);
        $resultSet->method('getResults')->willReturn([
            new Result(['_id' => 'elastic-document-id', '_source' => [
                'id' => $id,
                'pubkey' => $author,
                'kind' => 30041,
                'created_at' => 150,
                'content' => 'Chapter body',
                'tags' => [['d', 'Part:A']],
                'sig' => str_repeat('c', 128),
            ]]),
        ]);
        $index = $this->createMock(Index::class);
        $index->expects(self::once())->method('search')->with(self::callback(
            static fn (array $query): bool => $query['query']['bool']['filter'] === [
                ['terms' => ['pubkey' => [$author]]],
                ['terms' => ['kind' => [30041]]],
                ['terms' => ['tags_flat.d' => ['Part:A']]],
            ],
        ))->willReturn($resultSet);

        $events = $this->bookshelfIndex($index)->getChaptersByAuthors([$author], 1, ['Part:A']);

        self::assertCount(1, $events);
        self::assertSame($id, $events[0]->id);
        self::assertSame('Chapter body', $events[0]->content);
    }

    public function testIndexFailureReachesTheExistingUnavailableState(): void
    {
        $index = $this->createMock(Index::class);
        $index->expects(self::once())->method('search')->willThrowException(new \RuntimeException('offline'));

        $this->expectException(MercuryUnavailableException::class);
        $this->bookshelfIndex($index)->searchPublications('A book');
    }

    /** @dataProvider readerKinds */
    public function testReaderBatchSelectsOneRevisionPerFullCoordinate(int $kind, string $method): void
    {
        $author = str_repeat('a', 64);
        $otherAuthor = str_repeat('b', 64);
        $coordinates = [
            ['pubkey' => $author, 'identifier' => 'Part:A'],
            ['pubkey' => $otherAuthor, 'identifier' => 'Part:A'],
            ['pubkey' => $author, 'identifier' => ''],
        ];
        $buckets = [];
        foreach (array_slice($coordinates, 0, 2) as $position => $coordinate) {
            $id = str_repeat((string) ($position + 1), 64);
            $source = [
                'id' => $id,
                'pubkey' => $coordinate['pubkey'],
                'kind' => $kind,
                'created_at' => 150,
                'content' => 'Chapter body',
                'tags' => [['d', $coordinate['identifier']]],
                'sig' => str_repeat('c', 128),
            ];
            $buckets[] = ['latest' => ['hits' => ['hits' => [['_id' => $id, '_source' => $source]]]]];
        }
        $buckets[] = ['latest' => ['hits' => ['hits' => []]]];
        $resultSet = $this->createMock(ResultSet::class);
        $resultSet->expects(self::once())->method('getAggregation')->with('coordinates')->willReturn(['buckets' => $buckets]);

        $index = $this->createMock(Index::class);
        $index->expects(self::once())->method('search')->with(self::callback(
            static function (array $query) use ($coordinates, $kind): bool {
                self::assertSame(0, $query['size']);
                self::assertSame([['term' => ['kind' => $kind]]], $query['query']['bool']['filter']);
                $aggregation = $query['aggs']['coordinates'];
                $filters = $aggregation['filters']['filters'];
                self::assertCount(3, $filters);
                foreach ($coordinates as $position => $coordinate) {
                    self::assertSame([
                        ['term' => ['pubkey' => $coordinate['pubkey']]],
                        ['term' => ['tags_flat.d' => $coordinate['identifier']]],
                    ], $filters[$position]['bool']['filter']);
                }
                self::assertSame(1, $aggregation['aggs']['latest']['top_hits']['size']);
                self::assertSame([
                    ['created_at' => ['order' => 'desc']], ['id' => ['order' => 'asc']],
                ], $aggregation['aggs']['latest']['top_hits']['sort']);
                return true;
            },
        ))->willReturn($resultSet);

        $events = $this->bookshelfIndex($index)->{$method}($coordinates);

        self::assertSame([$author, $otherAuthor], array_column($events, 'pubkey'));
    }

    public static function readerKinds(): iterable
    {
        yield 'nested publication indexes' => [30040, 'getPublicationRevisions'];
        yield 'chapters' => [30041, 'getChapterRevisions'];
    }

    private function bookshelfIndex(Index $index): BookshelfIndex
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('getIndex')->with('books-test')->willReturn($index);
        $logger = new NullLogger();

        return new BookshelfIndex(
            new BooksIndex($client, $logger, 'books-test'),
            new EventQueryBuilder(),
            new PublicationQueryBuilder(),
            new NostrEventPresenter($logger),
        );
    }
}
