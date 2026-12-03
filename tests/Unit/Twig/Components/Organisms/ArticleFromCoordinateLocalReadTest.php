<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig\Components\Organisms;

use App\Entity\Article;
use App\Repository\ArticleRepository;
use App\Twig\Components\Organisms\ArticleFromCoordinate;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

final class ArticleFromCoordinateLocalReadTest extends TestCase
{
    private const AUTHOR = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @dataProvider legacyFlagsAndKinds */
    public function testMissingArticleStaysLocalEvenWithLegacyFetchFlag(bool $autoFetch, int $kind): void
    {
        [$component, $database] = $this->component();
        $coordinate = $kind . ':' . self::AUTHOR . ':section:edition';

        try {
            $component->mount($coordinate, $autoFetch, ['wss://hint.example'], 'weekly');

            self::assertNull($component->article);
            self::assertSame('Article not found', $component->error);
            self::assertSame($coordinate, $component->coordinate);
            self::assertSame((string) $kind, $component->parsedKind);
            self::assertSame(self::AUTHOR, $component->parsedPubkey);
            self::assertSame('section:edition', $component->parsedSlug);
            self::assertSame($autoFetch, $component->autoFetch);
            self::assertSame(['wss://hint.example'], $component->relayHints);
            self::assertSame('weekly', $component->mag);
        } finally {
            $database->close();
        }
    }

    public static function legacyFlagsAndKinds(): iterable
    {
        foreach ([false, true] as $autoFetch) {
            foreach ([30023, 30024] as $kind) {
                yield sprintf('%s-%s', $kind, $autoFetch ? 'enabled' : 'disabled') => [$autoFetch, $kind];
            }
        }
    }

    /** @dataProvider flags */
    public function testStoredArticleStillUsesLatestLocalProjection(bool $autoFetch): void
    {
        [$component, $database] = $this->component();
        try {
            foreach ([10, 20] as $timestamp) {
                $article = (new Article())
                    ->setPubkey(self::AUTHOR)
                    ->setSlug('section:edition')
                    ->setCreatedAt($timestamp)
                    ->setSig(str_repeat('b', 128))
                    ->setCurrentPlaces([]);
                $database->persist($article);
            }
            $database->flush();

            $component->mount('30023:' . self::AUTHOR . ':section:edition', $autoFetch);

            self::assertSame($article, $component->article);
            self::assertNull($component->error);
            self::assertSame('section:edition', $component->parsedSlug);
        } finally {
            $database->close();
        }
    }

    public static function flags(): iterable
    {
        yield 'default behavior' => [false];
        yield 'legacy fetch requested' => [true];
    }

    public function testInvalidCoordinateDoesNotQueryOrFetch(): void
    {
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::never())->method('createQueryBuilder');
        $component = new ArticleFromCoordinate($repository);
        $component->mount('invalid', true);

        self::assertSame('invalid', $component->coordinate);
        self::assertSame('Invalid coordinate format. Expected kind:pubkey:slug', $component->error);
        self::assertNull($component->article);
    }

    public function testComponentHasOnlyLocalRepositoryDependency(): void
    {
        $parameters = (new \ReflectionClass(ArticleFromCoordinate::class))->getConstructor()->getParameters();
        self::assertCount(1, $parameters);
        self::assertSame(ArticleRepository::class, (string) $parameters[0]->getType());
    }

    /** @return array{ArticleFromCoordinate, EntityManager} */
    private function component(): array
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('SQLite is required for the local Article query.');
        }
        $config = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 5) . '/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER));
        if (PHP_VERSION_ID >= 80400) {
            $config->enableNativeLazyObjects(true);
        } else {
            $config->setProxyDir(sys_get_temp_dir() . '/newsroom-article-coordinate-proxies');
            $config->setProxyNamespace('Tests\DoctrineProxies');
        }
        $database = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
        $database->getClassMetadata(Article::class)->setCustomRepositoryClass(\Doctrine\ORM\EntityRepository::class);
        (new SchemaTool($database))->createSchema([$database->getClassMetadata(Article::class)]);
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::once())->method('createQueryBuilder')->with('a')
            ->willReturn($database->createQueryBuilder()->select('a')->from(Article::class, 'a'));

        return [new ArticleFromCoordinate($repository), $database];
    }
}
