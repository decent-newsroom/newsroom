<?php

declare(strict_types=1);

namespace App\Tests\Unit\Unfold;

use App\Dto\UserMetadata;
use App\Entity\Event;
use App\Repository\ArticleRepository;
use App\Repository\EventRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\NostrKeyService;
use App\Service\ReadingListContentPreviewProvider;
use App\Unfold\EventReadGatewayAdapter;
use DecentNewsroom\UnfoldBundle\Admin\PublicationContext;
use DecentNewsroom\UnfoldBundle\Admin\PublicationMount;
use DecentNewsroom\UnfoldBundle\Cache\SiteConfigCacheWarmer;
use DecentNewsroom\UnfoldBundle\Config\PublicationSettings;
use DecentNewsroom\UnfoldBundle\Config\PublicationSettingsManager;
use DecentNewsroom\UnfoldBundle\Contract\SignedCategoryIndexPublisherInterface;
use DecentNewsroom\UnfoldBundle\Controller\Admin\CategoryContentController;
use DecentNewsroom\UnfoldBundle\Controller\Admin\PublicationAdminController;
use DecentNewsroom\UnfoldBundle\Theme\HandlebarsRenderer;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

final class HostedAdminLocalReadsTest extends TestCase
{
    private const AUTHOR = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const ROOT = '30040:' . self::AUTHOR . ':root';
    private const CHILD = '30040:' . self::AUTHOR . ':child';
    private const ABOUT = '30023:' . self::AUTHOR . ':about';
    private array $rendered = [];

    /** @dataProvider adminReads */
    public function testAdminGetNeverCallsRelays(string $action, bool $missing): void
    {
        $gateway = $this->gateway($missing);
        $twig = $this->twig();
        $settings = $this->createMock(PublicationSettingsManager::class);
        $settings->expects(self::never())->method('savePresentation');
        $warmer = $this->createMock(SiteConfigCacheWarmer::class);
        $warmer->expects(self::never())->method('warmPublication');
        $renderer = $this->createMock(HandlebarsRenderer::class);
        $renderer->method('getAvailableThemes')->willReturn(['default']);
        $controller = new PublicationAdminController($twig, $settings, $renderer, $gateway,
            $this->createMock(CsrfTokenManagerInterface::class), new NullLogger(), $warmer, $gateway);
        $request = Request::create('/admin/' . $action);
        $response = $action === 'overview'
            ? $controller->overview($this->publication())
            : $controller->$action($request, $this->publication());

        self::assertSame(200, $response->getStatusCode());
        $context = $this->rendered;
        if ($action === 'overview') {
            self::assertSame(!$missing, $context['metadataAvailable']);
            self::assertSame($missing ? 'root' : 'Local root', $context['title']);
        } elseif ($action === 'content') {
            self::assertSame($missing ? [] : [['coordinate' => self::CHILD, 'relayHint' => 'wss://hint.example', 'title' => 'Local child']], $context['categories']);
            self::assertSame($missing ? '' : self::ABOUT, $context['currentAboutArticle']);
            self::assertSame($missing ? null : 'Local about', $context['aboutArticleTitle']);
        } else {
            self::assertSame($missing ? '' : self::ABOUT, $context['currentAboutArticle']);
            self::assertSame($missing ? null : 'Local about', $context['aboutArticleTitle']);
        }
    }

    public static function adminReads(): iterable
    {
        foreach (['overview', 'content', 'settings'] as $action) {
            yield $action . ' present' => [$action, false];
            yield $action . ' missing' => [$action, true];
        }
    }

    /** @dataProvider categoryReads */
    public function testCategoryInventoryAndIndirectProfilesStayLocal(bool $missing, bool $foreign): void
    {
        $gateway = $this->gateway($missing);
        $articles = $this->createMock(ArticleRepository::class);
        $articles->method('findByCoordinates')->willReturn([]);
        $events = $this->createMock(EventRepository::class);
        $leaf = $this->event(30023, 'about', [['title', 'Local preview']]);
        $events->method('findByCoordinates')->willReturn([self::ABOUT => $leaf]);
        $events->method('findByNaddr')->willReturn(null);
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->expects(!$missing && !$foreign ? self::once() : self::never())
            ->method('getMultipleMetadata')->with([self::AUTHOR], false)
            ->willReturn([self::AUTHOR => new UserMetadata(name: 'Local author')]);
        $previews = new ReadingListContentPreviewProvider($articles, $events, $metadata, new NostrKeyService());
        $publisher = $this->createMock(SignedCategoryIndexPublisherInterface::class);
        $publisher->expects(self::never())->method('publish');
        $warmer = $this->createMock(SiteConfigCacheWarmer::class);
        $warmer->expects(self::never())->method('warmCategoryMutation');
        $controller = new CategoryContentController($gateway, $gateway, $previews, $publisher,
            $this->createMock(CsrfTokenManagerInterface::class), $this->twig(), $warmer, new NullLogger());
        $request = Request::create('/admin/content/category', 'GET', [
            'category' => $foreign ? '30040:' . self::AUTHOR . ':foreign' : self::CHILD,
        ]);
        $response = $controller->detail($request, $this->publication());

        self::assertSame($missing || $foreign ? 422 : 200, $response->getStatusCode());
        if (!$missing && !$foreign) {
            self::assertSame('Local preview', $this->rendered['inventory'][0]['title']);
            self::assertSame('Local author', $this->rendered['inventory'][0]['author']);
            self::assertNull($this->rendered['inventory'][1]['title']);
            self::assertSame('30023:' . self::AUTHOR . ':missing', $this->rendered['inventory'][1]['coordinate']);
        }
    }

    public static function categoryReads(): iterable
    {
        yield 'local previews and unresolved entry' => [false, false];
        yield 'missing root' => [true, false];
        yield 'unattached category' => [false, true];
    }

    private function gateway(bool $missing): EventReadGatewayAdapter
    {
        $root = $this->event(30040, 'root', [['title', 'Local root'], ['a', self::CHILD, 'wss://hint.example'], ['a', self::ABOUT]]);
        $child = $this->event(30040, 'child', [['title', 'Local child'], ['a', self::ABOUT], ['a', '30023:' . self::AUTHOR . ':missing']]);
        $about = $this->event(30023, 'about', [['title', 'Local about']]);
        $events = $missing ? [] : [self::ROOT => $root, self::CHILD => $child, self::ABOUT => $about];
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findLatestIndexByIdentifier')
            ->willReturnCallback(static fn(string $author, string $identifier): ?Event => $events['30040:' . $author . ':' . $identifier] ?? null);
        $repository->method('findByNaddr')
            ->willReturnCallback(static fn(int $kind, string $author, string $identifier): ?Event => $events[$kind . ':' . $author . ':' . $identifier] ?? null);
        $client = $this->createMock(NostrClient::class);
        $client->expects(self::never())->method('getEventByNaddr');
        $client->expects(self::never())->method('getEventsByCoordinates');
        return new EventReadGatewayAdapter($repository, $client);
    }

    private function twig(): Environment
    {
        $twig = $this->createMock(Environment::class);
        $twig->method('render')->willReturnCallback(function (string $template, array $context): string {
            $this->rendered = $context;
            return 'Local admin page';
        });
        return $twig;
    }

    private function publication(): PublicationContext
    {
        return new PublicationContext(self::ROOT, new PublicationSettings(self::ROOT), PublicationMount::SUBDOMAIN, '/admin');
    }

    private function event(int $kind, string $identifier, array $tags): Event
    {
        $event = new Event();
        $event->setId(hash('sha256', $kind . $identifier));
        $event->setPubkey(self::AUTHOR);
        $event->setKind($kind);
        $event->setTags([['d', $identifier], ...$tags]);
        $event->setContent('');
        $event->setCreatedAt(123);
        $event->setSig('');
        return $event;
    }
}
