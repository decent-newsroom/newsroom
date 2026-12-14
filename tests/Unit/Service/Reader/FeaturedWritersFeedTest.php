<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Reader;

use App\Dto\UserMetadata;
use App\Entity\Article;
use App\Repository\ArticleRepository;
use App\Repository\UserEntityRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Reader\FeaturedWritersFeed;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use PHPUnit\Framework\TestCase;

final class FeaturedWritersFeedTest extends TestCase
{
    public function testLoadUsesLocalMetadataForMissingProfile(): void
    {
        $pubkey = str_repeat('a', 64);
        $article = new Article();
        $article->setPubkey($pubkey);
        $users = $this->createMock(UserEntityRepository::class);
        $users->expects(self::once())->method('findFeaturedWriterNpubs')->willReturn([PublicKey::fromHex($pubkey)->toBech32()]);
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::once())->method('findLatestByPubkeys')->with([$pubkey], 50)->willReturn([$article]);
        $cache = $this->createMock(RedisCacheService::class);
        $cache->expects(self::once())->method('getMultipleMetadata')
            ->with([$pubkey], false)->willReturn([$pubkey => UserMetadata::createDefault($pubkey)]);

        $result = (new FeaturedWritersFeed($users, $articles, $cache))->load();

        self::assertSame([$article], $result['articles']);
        self::assertArrayHasKey($pubkey, $result['authorsMetadata']);
    }

    public function testMalformedFeaturedIdentityDoesNotPreventOtherWritersFromRendering(): void
    {
        $pubkey = str_repeat('b', 64);
        $users = $this->createMock(UserEntityRepository::class);
        $users->method('findFeaturedWriterNpubs')->willReturn(['npub1bad', PublicKey::fromHex($pubkey)->toBech32()]);
        $article = (new Article())->setPubkey($pubkey);
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::once())->method('findLatestByPubkeys')->with([$pubkey], 50)->willReturn([$article]);
        $feed = new FeaturedWritersFeed($users, $articles, $this->createMock(RedisCacheService::class));

        self::assertSame([$article], $feed->articles());
    }
}
