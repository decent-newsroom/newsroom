<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Search;

use App\Dto\SearchFilters;
use App\Repository\ArticleRepository;
use App\Service\Search\ElasticsearchArticleSearch;
use App\Service\MutedPubkeysService;
use Elastica\Query;
use FOS\ElasticaBundle\Finder\FinderInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ElasticsearchArticleSearchTest extends TestCase
{
    public function testTopicSearchExcludesMutedAuthorsBeforePagination(): void
    {
        $finder = $this->createMock(FinderInterface::class);
        $finder->expects(self::once())->method('find')->willReturnCallback(static function (Query $query): array {
            $data = $query->toArray();
            self::assertContains(['terms' => ['pubkey' => ['muted-key']]], $data['query']['bool']['must_not']);
            self::assertSame(10, $data['from']);
            self::assertSame(5, $data['size']);
            return [];
        });
        $muted = $this->createMock(MutedPubkeysService::class);
        $muted->method('getMutedPubkeys')->willReturn(['muted-key']);
        $service = new ElasticsearchArticleSearch($finder, new NullLogger(), $this->createMock(ArticleRepository::class), mutedPubkeys: $muted);
        $service->findByTopics(['news'], 5, 10);
    }

    public function testOldestFirstAndDateRangeUseInclusiveStartAndExclusiveNextDay(): void
    {
        $queries = [];
        $finder = $this->createMock(FinderInterface::class);
        $finder->expects(self::once())
            ->method('find')
            ->willReturnCallback(static function (Query $query) use (&$queries): array {
                $queries[] = $query->toArray();

                return [];
            });

        $service = new ElasticsearchArticleSearch($finder, new NullLogger(), $this->createMock(ArticleRepository::class));
        $service->advancedSearch('', new SearchFilters(
            dateFrom: '2026-09-01',
            dateTo: '2026-09-25',
            sortBy: 'oldest',
        ));

        self::assertCount(1, $queries);
        self::assertSame([['createdAt' => ['order' => 'asc']]], $queries[0]['sort']);
        $range = $queries[0]['query']['bool']['filter'][0]['range']['createdAt'];
        self::assertSame('2026-09-01T00:00:00Z', $range['gte']);
        self::assertSame('2026-09-26T00:00:00Z', $range['lt']);
        self::assertArrayNotHasKey('lte', $range);
        self::assertArrayHasKey('must', $queries[0]['query']['bool']);
    }

    public function testLiteralZeroAddsAFullTextQuery(): void
    {
        $captured = null;
        $finder = $this->createMock(FinderInterface::class);
        $finder->expects(self::once())
            ->method('find')
            ->willReturnCallback(static function (Query $query) use (&$captured): array {
                $captured = $query->toArray();

                return [];
            });

        $service = new ElasticsearchArticleSearch($finder, new NullLogger(), $this->createMock(ArticleRepository::class));
        $service->advancedSearch('0', new SearchFilters(sortBy: 'oldest'));

        self::assertNotNull($captured);
        self::assertSame('0', $captured['query']['bool']['must'][0]['multi_match']['query']);
    }

    public function testLatestFeedUsesMetadataQualifiedLocalRepositoryEvenWhenElasticsearchIsEnabled(): void
    {
        $finder = $this->createMock(FinderInterface::class);
        $finder->expects(self::never())->method('find');

        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::once())
            ->method('findLatestForRecentFeed')
            ->with(12, ['muted-pubkey'])
            ->willReturn([]);

        $service = new ElasticsearchArticleSearch($finder, new NullLogger(), $repository);
        self::assertSame([], $service->findLatest(12, ['muted-pubkey']));
    }
}
