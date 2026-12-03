<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Article;
use App\Enum\KindsEnum;
use App\Factory\ArticleFactory;
use App\Repository\ArticleRepository;
use App\Service\BrowserArticleProjector;
use App\Service\Cache\RedisViewStore;
use App\Service\Cache\RedisCacheService;
use App\Service\Graph\EventIngestionListener;
use App\Service\Nostr\AuthorIngestionGate;
use App\Service\ReplaceableEventCleanupService;
use App\Service\UserRolePromoter;
use App\Util\CommonMark\Converter;
use App\Repository\EventRepository;
use AsciiDocConverter;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Twig\Environment as TwigEnvironment;

final class BrowserArticleProjectorTest extends TestCase
{
    public function testSharedArticleProjectionRunsInsideLocalRenderingWithoutProfileDispatcher(): void
    {
        $event = (object) [
            'id' => str_repeat('a', 64), 'pubkey' => str_repeat('b', 64),
            'kind' => 30023, 'created_at' => 1000, 'content' => 'nostr:npub1example https://youtube.com/watch?v=example',
            'tags' => [['d', 'slug']], 'sig' => str_repeat('c', 128),
        ];
        $article = (new Article())->setEventId($event->id)->setPubkey($event->pubkey)
            ->setKind(KindsEnum::LONGFORM)->setSlug('slug')->setCreatedAt(1000)->setContent($event->content);
        $factory = $this->createMock(ArticleFactory::class);
        $factory->expects(self::once())->method('createFromLongFormContentEvent')->with($event)->willReturn($article);
        $repo = $this->createMock(ArticleRepository::class);
        $repo->method('findOneBy')->willReturn(null);
        $repo->method('findAllRevisionsByCoordinate')->willReturn([]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('isOpen')->willReturn(true);
        $em->method('getRepository')->willReturn($repo);
        $em->expects(self::once())->method('persist')->with($article);
        $em->expects(self::once())->method('flush');
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($em);
        $converter = $this->createMock(Converter::class);
        $local = false;
        $converter->expects(self::once())->method('withLocalRendering')->willReturnCallback(
            static function (callable $render) use (&$local): void {
                $local = true;
                try { $render(); } finally { $local = false; }
            },
        );
        $converter->expects(self::once())->method('convertToHTML')->willReturnCallback(
            static function () use (&$local): string {
                self::assertTrue($local);
                return '<p>local</p>';
            },
        );
        $graph = $this->createMock(EventIngestionListener::class);
        $graph->expects(self::once())->method('processRawEvent')->with($event);
        $projector = new BrowserArticleProjector(
            $factory, $registry, new NullLogger(), $converter,
            $this->createMock(UserRolePromoter::class), $graph,
            $this->createMock(ReplaceableEventCleanupService::class),
            $this->createMock(RedisViewStore::class), $this->createMock(AuthorIngestionGate::class),
        );
        $projector->project($event);
        self::assertSame('<p>local</p>', $article->getProcessedHtml());
    }

    public function testRealConverterLocalModeDoesNotRefreshMetadataOrEmbedWebContent(): void
    {
        $pubkey = str_repeat('a', 64);
        $cache = $this->createMock(RedisCacheService::class);
        $cache->expects(self::once())->method('getMultipleMetadata')->with([$pubkey], false)->willReturn([]);
        $cache->expects(self::never())->method('getMetadata');
        $converter = new Converter(
            $cache, $this->createMock(TwigEnvironment::class), $this->createMock(ArticleFactory::class),
            new AsciiDocConverter(), $this->createMock(EventRepository::class),
        );
        $html = $converter->withLocalRendering(
            fn (): string => $converter->convertToHTML('https://youtube.com/watch?v=example', null, 30023, [['p', $pubkey]]),
        );
        self::assertStringNotContainsString('embedded-content', $html);
        self::assertStringNotContainsString('<iframe', $html);
    }
}
