<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Reader;

use App\Entity\Article;
use App\Repository\ArticleRepository;
use App\Service\Reader\PublicArticleSelection;
use App\Service\MutedPubkeysService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Contracts\Cache\CacheInterface;

final class PublicArticleSelectionTest extends TestCase
{
    public function testMuteChangeInvalidatesCachedSelection(): void
    {
        $article = (new Article())->setId(1)->setPubkey('muted-key');
        $muted = $this->createMock(MutedPubkeysService::class);
        $muted->method('getMutedPubkeys')->willReturnOnConsecutiveCalls([], ['muted-key']);
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::never())->method('findBy');
        $selection = new PublicArticleSelection(new ArrayAdapter(), $repository, $muted);

        self::assertSame([$article], $selection->load('topics', static fn (): array => [$article]));
        self::assertSame([], $selection->load('topics', static fn (): array => [$article]));
    }

    public function testCacheHitReloadsOnlyPublicRowsAndPreservesSelectionOrder(): void
    {
        $first = (new Article())->setId(3);
        $removed = (new Article())->setId(2);
        $last = (new Article())->setId(1);
        $exclusive = (new Article())->setId(4)->setEssayistExclusive(true);
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::once())->method('findBy')
            ->with(['id' => [3, 2, 1], 'essayistExclusive' => false])
            ->willReturn([$last, $first]);
        $selection = new PublicArticleSelection(new ArrayAdapter(), $repository);

        self::assertSame([$first, $removed, $last], $selection->load('test', static fn (): array => [$first, $removed, $last, $exclusive]));
        self::assertSame([$first, $last], $selection->load('test', static fn (): never => self::fail('A cache hit must skip search.')));
    }

    public function testAnEmptySelectionCanRecoverOnTheNextRequest(): void
    {
        $article = (new Article())->setId(1);
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::never())->method('findBy');
        $selection = new PublicArticleSelection(new ArrayAdapter(), $repository);

        self::assertSame([], $selection->load('test', static fn (): array => []));
        self::assertSame([$article], $selection->load('test', static fn (): array => [$article]));
    }

    public function testRedisFailureFallsBackToThePublicSelection(): void
    {
        $article = (new Article())->setId(1);
        $exclusive = (new Article())->setId(2)->setEssayistExclusive(true);
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('get')->willThrowException(new \RedisException('Unavailable'));
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::never())->method('findBy');

        $selection = new PublicArticleSelection($cache, $repository);

        self::assertSame([$article], $selection->load('test', static fn (): array => [$article, $exclusive]));
    }
}
