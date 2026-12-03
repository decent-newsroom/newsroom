<?php

declare(strict_types=1);

namespace App\Tests\Unit\Unfold;

use App\Dto\UserMetadata;
use App\Entity\Event;
use App\Repository\EventRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Nostr\NostrClient;
use App\Unfold\EventReadGatewayAdapter;
use App\Unfold\ProfileMetadataAdapter;
use DecentNewsroom\UnfoldBundle\Cache\StaleWhileRevalidateCache;
use DecentNewsroom\UnfoldBundle\Config\SiteConfigLoader;
use DecentNewsroom\UnfoldBundle\Content\ContentProvider;
use DecentNewsroom\UnfoldBundle\Content\PostData;
use DecentNewsroom\UnfoldBundle\Contract\CommentProviderInterface;
use DecentNewsroom\UnfoldBundle\Contract\InteractionReaderInterface;
use DecentNewsroom\UnfoldBundle\Contract\InteractionPage;
use DecentNewsroom\UnfoldBundle\Contract\InteractionTarget;
use DecentNewsroom\UnfoldBundle\Contract\NostrEvent;
use DecentNewsroom\UnfoldBundle\Contract\MarkdownConverterInterface;
use DecentNewsroom\UnfoldBundle\Contract\PublicationSite;
use DecentNewsroom\UnfoldBundle\Controller\SiteController;
use DecentNewsroom\UnfoldBundle\Http\HostResolver;
use DecentNewsroom\UnfoldBundle\Http\RouteMatcher;
use DecentNewsroom\UnfoldBundle\Theme\ContextBuilder;
use DecentNewsroom\UnfoldBundle\Theme\HandlebarsRenderer;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class HostedLocalReadsTest extends TestCase
{
    private const AUTHOR = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @dataProvider pages */
    public function testColdHostedPageUsesOnlyLocalEventsAndProfiles(string $path, bool $missing): void
    {
        $root = $this->event(30040, 'root', [
            ['a', $this->coordinate(30040, 'section')],
            ['a', $this->coordinate(30040, 'missing-section')],
        ]);
        $section = $this->event(30040, 'section', [
            ['a', $this->coordinate(30023, 'story')],
            ['a', $this->coordinate(30023, 'missing')],
            ['a', $this->coordinate(30023, 'scoped')],
        ]);
        $story = $this->event(30023, 'story');
        $scoped = $this->event(30023, 'scoped', [['s', 'private']]);
        $events = [
            $this->coordinate(30040, 'root') => $root,
            $this->coordinate(30040, 'section') => $section,
            $this->coordinate(30023, 'story') => $story,
            $this->coordinate(30023, 'scoped') => $scoped,
        ];
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findLatestIndexByIdentifier')
            ->willReturnCallback(fn(string $author, string $identifier): ?Event => $events['30040:' . $author . ':' . $identifier] ?? null);
        $repository->method('findByNaddr')
            ->willReturnCallback(fn(int $kind, string $author, string $identifier): ?Event => $events[$kind . ':' . $author . ':' . $identifier] ?? null);
        $repository->method('findByCoordinates')
            ->willReturnCallback(static fn(array $coordinates): array => array_intersect_key($events, array_flip($coordinates)));
        $client = $this->createMock(NostrClient::class);
        $client->expects(self::never())->method('getEventByNaddr');
        $client->expects(self::never())->method('getEventsByCoordinates');
        $gateway = new EventReadGatewayAdapter($repository, $client);
        $cache = new class extends ArrayAdapter {
            public int $writes = 0;
            public function save(CacheItemInterface $item): bool
            {
                ++$this->writes;
                return parent::save($item);
            }
            public function deleteItem(mixed $key): bool
            {
                ++$this->writes;
                return parent::deleteItem($key);
            }
        };
        $logger = new NullLogger();
        $swr = new StaleWhileRevalidateCache($cache, $logger);
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->method('getMetadata')->with(self::anything(), false)
            ->willReturn(new UserMetadata(name: 'Local writer'));
        $metadata->method('getMultipleMetadata')->with(self::anything(), false)
            ->willReturn([self::AUTHOR => new UserMetadata(name: 'Local writer')]);
        $markdown = $this->createMock(MarkdownConverterInterface::class);
        $markdown->method('convertToHTML')->willReturn('<p>Local content</p>');
        $comments = $this->createMock(CommentProviderInterface::class);
        $comments->method('findByCoordinate')->willReturn([]);
        $reader = $this->createMock(InteractionReaderInterface::class);
        $reader->expects(self::never())->method('refresh');
        $post = PostData::fromEvent(new NostrEvent($story->getId(), self::AUTHOR, 30023, 'Local content', $story->getTags(), 123, $story->getSig()));
        $reader->method('target')->willReturn(new InteractionTarget($this->coordinate(30040, 'root'), $post));
        $reader->method('thread')->willReturn(new InteractionPage([], null, 0));
        $context = new ContextBuilder($markdown, $cache, new ProfileMetadataAdapter($metadata), $comments, interactionReader: $reader);
        $renderer = $this->createMock(HandlebarsRenderer::class);
        $renderer->expects($missing ? self::never() : self::once())->method('render')->willReturn('Local page');
        $controller = new SiteController(
            $this->createMock(HostResolver::class),
            new SiteConfigLoader($gateway, $swr, $logger),
            new ContentProvider($gateway, $swr, $logger),
            new RouteMatcher(),
            $context,
            $renderer,
            $logger,
        );
        $request = Request::create('https://publication.localhost' . $path);
        $request->attributes->set('_unfold_site', new PublicationSite('publication', $this->coordinate(30040, 'root')));
        try {
            $response = $controller($request);
            self::assertFalse($missing, 'Missing content must return 404');
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('Local page', $response->getContent());
        } catch (NotFoundHttpException $e) {
            if (!$missing) {
                throw $e;
            }
        }
        self::assertSame(0, $cache->writes);
    }

    public static function pages(): iterable
    {
        yield 'home with missing category and leaves' => ['/', false];
        yield 'category with missing leaves' => ['/section', false];
        yield 'local post' => ['/a/story', false];
        yield 'about' => ['/about', false];
        yield 'missing post' => ['/a/missing', true];
        yield 'scoped post' => ['/a/scoped', true];
    }

    public function testMissingPublicationDoesNotFallBackToRelays(): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())->method('findLatestIndexByIdentifier')->willReturn(null);
        $client = $this->createMock(NostrClient::class);
        $client->expects(self::never())->method('getEventByNaddr');
        $client->expects(self::never())->method('getEventsByCoordinates');
        $logger = new NullLogger();
        $loader = new SiteConfigLoader(
            new EventReadGatewayAdapter($repository, $client),
            new StaleWhileRevalidateCache(new ArrayAdapter(), $logger),
            $logger,
        );

        self::assertSame('', $loader->loadFromCoordinate($this->coordinate(30040, 'missing'))->pubkey);
    }

    public function testProfileMissKeepsLocalDefaultWithoutSchedulingRefresh(): void
    {
        $cache = $this->createMock(RedisCacheService::class);
        $default = UserMetadata::createDefault(self::AUTHOR);
        $cache->expects(self::once())->method('getMetadata')->with(self::AUTHOR, false)->willReturn($default);
        $cache->expects(self::once())->method('getMultipleMetadata')->with([self::AUTHOR], false)
            ->willReturn([self::AUTHOR => $default]);
        $adapter = new ProfileMetadataAdapter($cache);

        self::assertSame($default->name, $adapter->getMetadata(self::AUTHOR)->name);
        self::assertSame($default->name, $adapter->getMultipleMetadata([self::AUTHOR])[self::AUTHOR]->name);
    }

    private function event(int $kind, string $identifier, array $tags = []): Event
    {
        $event = new Event();
        $event->setId(hash('sha256', $this->coordinate($kind, $identifier)));
        $event->setKind($kind);
        $event->setPubkey(self::AUTHOR);
        $event->setTags([['d', $identifier], ['title', ucfirst($identifier)], ...$tags]);
        $event->setContent('Local content');
        $event->setCreatedAt(123);
        $event->setSig(str_repeat('f', 128));

        return $event;
    }

    private function coordinate(int $kind, string $identifier): string
    {
        return $kind . ':' . self::AUTHOR . ':' . $identifier;
    }
}
