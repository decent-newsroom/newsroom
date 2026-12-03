<?php

declare(strict_types=1);

namespace DecentNewsroom\UnfoldBundle\Tests\UnfoldBundle\Content;

use DecentNewsroom\UnfoldBundle\Cache\SiteConfigCacheWarmer;
use DecentNewsroom\UnfoldBundle\Cache\StaleWhileRevalidateCache;
use DecentNewsroom\UnfoldBundle\Config\SiteConfig;
use DecentNewsroom\UnfoldBundle\Config\SiteConfigLoader;
use DecentNewsroom\UnfoldBundle\Content\ContentProvider;
use DecentNewsroom\UnfoldBundle\Contract\CommentProviderInterface;
use DecentNewsroom\UnfoldBundle\Contract\EventReadGatewayInterface;
use DecentNewsroom\UnfoldBundle\Contract\LocalEventReadGatewayInterface;
use DecentNewsroom\UnfoldBundle\Contract\MarkdownConverterInterface;
use DecentNewsroom\UnfoldBundle\Contract\NostrEvent;
use DecentNewsroom\UnfoldBundle\Contract\ProfileMetadata;
use DecentNewsroom\UnfoldBundle\Contract\ProfileMetadataProviderInterface;
use DecentNewsroom\UnfoldBundle\Theme\ContextBuilder;
use DecentNewsroom\UnfoldBundle\Theme\HandlebarsRenderer;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

interface PassiveLocalGateway extends EventReadGatewayInterface, LocalEventReadGatewayInterface {}

final class CountingUnfoldCache extends ArrayAdapter
{
    public int $writes = 0;
    public array $keys = [];

    public function save(CacheItemInterface $item): bool
    {
        ++$this->writes;
        $this->keys[$item->getKey()] = true;
        return parent::save($item);
    }

    public function deleteItem(mixed $key): bool
    {
        ++$this->writes;
        return parent::deleteItem($key);
    }
}

final class PassiveHostedReadsTest extends TestCase
{
    private const AUTHOR = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const ROOT = '30040:' . self::AUTHOR . ':root';
    private const CATEGORY = '30040:' . self::AUTHOR . ':category';
    private const ARTICLE = '30023:' . self::AUTHOR . ':article';

    public function testColdWarmStaleAndPlaceholderReadsNeverWriteOrFetch(): void
    {
        $events = [
            self::ROOT => $this->event(30040, 'root', [['a', self::CATEGORY]]),
            self::CATEGORY => $this->event(30040, 'category', [['a', self::ARTICLE]]),
            self::ARTICLE => $this->event(30023, 'article'),
        ];
        $gateway = $this->createMock(PassiveLocalGateway::class);
        $gateway->expects(self::never())->method('findByCoordinate');
        $gateway->expects(self::never())->method('findByCoordinates');
        $gateway->method('findLocalByCoordinate')->willReturnCallback(static fn(string $coordinate) => $events[$coordinate] ?? null);
        $gateway->method('findLocalByCoordinates')->willReturnCallback(static fn(array $coordinates) => array_intersect_key($events, array_flip($coordinates)));
        $cache = new CountingUnfoldCache();
        $logger = new NullLogger();
        $swr = new StaleWhileRevalidateCache($cache, $logger);
        $loader = new SiteConfigLoader($gateway, $swr, $logger);
        $provider = new ContentProvider($gateway, $swr, $logger);

        $site = $loader->loadFromCoordinate(self::ROOT);
        self::assertSame('root', $site->title);
        self::assertSame([self::ARTICLE], array_column($provider->getPublicationInventory($site), 'coordinate'));
        self::assertSame(0, $cache->writes);

        $warmer = new SiteConfigCacheWarmer($loader, $provider, $logger);
        self::assertTrue($warmer->warmPublication(self::ROOT));
        self::assertGreaterThan(0, $cache->writes);
        $cache->writes = 0;
        $site = $loader->loadFromCoordinate(self::ROOT);
        self::assertSame([self::ARTICLE], array_column($provider->getPublicationInventory($site), 'coordinate'));
        self::assertSame(0, $cache->writes);

        foreach (array_keys($cache->keys) as $key) {
            if (str_ends_with($key, '_meta')) {
                $item = $cache->getItem($key);
                $item->set(['cached_at' => time() - 600, 'is_placeholder' => false]);
                $cache->save($item);
            }
        }
        $cache->writes = 0;
        self::assertSame([self::ARTICLE], array_column($provider->getPublicationInventory($loader->loadFromCoordinate(self::ROOT)), 'coordinate'));
        self::assertSame(0, $cache->writes);

        $key = 'v4_site_config_coord_' . md5(self::ROOT);
        $item = $cache->getItem($key . '_meta');
        $item->set(['cached_at' => 0, 'is_placeholder' => true]);
        $cache->save($item);
        $cache->writes = 0;
        self::assertSame('root', $loader->loadFromCoordinate(self::ROOT)->title);
        self::assertSame(0, $cache->writes);
    }

    public function testGenericHostNeverUsesNetworkFallbackOnPageReadsButCanWarm(): void
    {
        $gateway = $this->createMock(EventReadGatewayInterface::class);
        $gateway->expects(self::once())->method('findByCoordinate')->with(self::ROOT, [])
            ->willReturn($this->event(30040, 'root', [['a', self::ARTICLE]]));
        $gateway->expects(self::once())->method('findByCoordinates')->with([self::ARTICLE])
            ->willReturn([self::ARTICLE => $this->event(30023, 'article')]);
        $cache = new CountingUnfoldCache();
        $logger = new NullLogger();
        $swr = new StaleWhileRevalidateCache($cache, $logger);
        $loader = new SiteConfigLoader($gateway, $swr, $logger);
        $provider = new ContentProvider($gateway, $swr, $logger);
        $site = $loader->loadFromCoordinate(self::ROOT);
        self::assertSame('Loading...', $site->title);
        $siteWithReference = new SiteConfig(self::ROOT, 'Root', '', null, [], self::AUTHOR, rootArticleCoordinates: [self::ARTICLE]);
        self::assertSame([], $provider->getPublicationInventory($siteWithReference));
        self::assertNull($provider->getAboutArticle($siteWithReference));
        self::assertSame(0, $cache->writes);

        self::assertTrue((new SiteConfigCacheWarmer($loader, $provider, $logger))->warmPublication(self::ROOT));
        $cache->writes = 0;
        self::assertSame([self::ARTICLE], array_column($provider->getPublicationInventory($loader->loadFromCoordinate(self::ROOT)), 'coordinate'));
        self::assertSame(0, $cache->writes);
    }

    public function testStaleReadDoesNotScheduleShutdownRefresh(): void
    {
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        if (!is_file($autoload)) {
            $autoload = dirname(__DIR__, 5) . '/vendor/autoload.php';
        }
        $code = <<<'PHP'
require $argv[1];
$pool = new Symfony\Component\Cache\Adapter\ArrayAdapter();
$item = $pool->getItem('entry');
$item->set('stale');
$pool->save($item);
$meta = $pool->getItem('entry_meta');
$meta->set(['cached_at' => time() - 600, 'is_placeholder' => false]);
$pool->save($meta);
$calls = 0;
$cache = new DecentNewsroom\UnfoldBundle\Cache\StaleWhileRevalidateCache($pool, new Psr\Log\NullLogger());
echo $cache->read('entry', function () use (&$calls) { ++$calls; return 'new'; });
register_shutdown_function(function () use (&$calls, $pool) {
    echo ':' . $calls . ':' . $pool->getItem('entry')->get();
});
PHP;
        $process = proc_open([PHP_BINARY, '-r', $code, $autoload], [
            1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $error);
        self::assertSame('stale:0:stale', $output);
    }

    public function testHtmlConversionAndColdThemeCompilationDoNotWriteSharedCache(): void
    {
        $cache = new CountingUnfoldCache();
        $profiles = $this->createMock(ProfileMetadataProviderInterface::class);
        $profiles->method('getMetadata')->willReturn(new ProfileMetadata());
        $comments = $this->createMock(CommentProviderInterface::class);
        $comments->method('findByCoordinate')->willReturn([]);
        $converter = $this->createMock(MarkdownConverterInterface::class);
        $converter->expects(self::once())->method('convertToHTML')->willReturn('<p>Content</p>');
        $builder = new ContextBuilder($converter, $cache, $profiles, $comments);
        $post = \DecentNewsroom\UnfoldBundle\Content\PostData::fromEvent($this->event(30023, 'article'));
        $site = new SiteConfig(self::ROOT, 'Root', '', null, [], self::AUTHOR);
        self::assertSame('<p>Content</p>', $builder->buildPostContext($site, [], $post)['post']['html']);
        self::assertSame(0, $cache->writes);

        // A non-existent cache directory remains non-existent after rendering.
        $path = __DIR__ . '/nonexistent-theme-cache';
        self::assertDirectoryDoesNotExist($path);
        $renderer = new HandlebarsRenderer(new NullLogger(), dirname(__DIR__, 3) . '/Resources/themes', $path);
        self::assertNotSame('', $renderer->render('index', $builder->buildHomeContext($site, [], [])));
        self::assertDirectoryDoesNotExist($path);
    }

    private function event(int $kind, string $identifier, array $tags = []): NostrEvent
    {
        return new NostrEvent($identifier, self::AUTHOR, $kind, 'Content', [['d', $identifier], ['title', $identifier], ...$tags], 1, 'sig');
    }
}
