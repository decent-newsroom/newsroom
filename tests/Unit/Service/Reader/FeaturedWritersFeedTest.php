<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Reader;

use App\Dto\UserMetadata;
use App\Entity\Article;
use App\Entity\User;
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
        $user = new User();
        $user->setNpub(PublicKey::fromHex($pubkey)->toBech32());
        $article = new Article();
        $article->setPubkey($pubkey);
        $users = $this->createMock(UserEntityRepository::class);
        $users->method('findFeaturedWriters')->willReturn([$user]);
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::once())->method('findLatestByPubkeys')->with([$pubkey], 50)->willReturn([$article]);
        $cache = $this->createMock(RedisCacheService::class);
        $cache->expects(self::once())->method('getMultipleMetadata')
            ->with([$pubkey], false)->willReturn([$pubkey => UserMetadata::createDefault($pubkey)]);

        $result = (new FeaturedWritersFeed($users, $articles, $cache))->load();

        self::assertSame([$article], $result['articles']);
        self::assertArrayHasKey($pubkey, $result['authorsMetadata']);
    }
}
