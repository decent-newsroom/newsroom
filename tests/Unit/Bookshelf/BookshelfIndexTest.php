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
