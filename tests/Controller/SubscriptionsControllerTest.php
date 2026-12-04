<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Event;
use App\Entity\Update;
use App\Entity\User;
use App\Repository\DeletedEventRepository;
use App\Repository\EventRepository;
use App\Repository\HiddenCoordinateRepository;
use App\Repository\UpdateRepository;
use App\Repository\UpdateSubscriptionRepository;
use App\Repository\VisitRepository;
use App\Security\UserDTOProvider;
use App\Service\Nostr\NostrKeyService;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\UserMuteListService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\UX\Turbo\TurboBundle;

final class SubscriptionsControllerTest extends WebTestCase
{
    /** @dataProvider readerPages */
    public function testFreeReaderCanOpenSubscriptionPages(string $path, string $heading): void
    {
        $client = static::createClient();
        $this->login($client);
        $publishData = json_encode([
            'title' => 'A sample article',
            'slug' => 'sample-article-publish-marker',
            'pubkey' => str_repeat('a', 64),
        ], JSON_THROW_ON_ERROR);
        $session = $client->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        $session->getFlashBag()->add('article_published', $publishData);
        $session->getFlashBag()->add('error', 'updates.errors.invalidInput');
        $session->save();

        $updates = $this->createMock(UpdateRepository::class);
        $updates->method('findRecentForUser')->willReturn([]);
        static::getContainer()->set(UpdateRepository::class, $updates);
        $sources = $this->createMock(UpdateSubscriptionRepository::class);
        $sources->method('findActiveForUser')->willReturn([]);
        static::getContainer()->set(UpdateSubscriptionRepository::class, $sources);

        $client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('private'));
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSelectorTextContains('h1', $heading);
        self::assertSelectorExists('meta[name="turbo-cache-control"][content="no-cache"]');
        self::assertSelectorNotExists('a[href="/subscription/updates-pro"]');
        self::assertSelectorTextContains('.notice.error', 'Could not recognize that identifier.');
        self::assertSelectorNotExists('.notice.article_published');
        self::assertStringNotContainsString('sample-article-publish-marker', $client->getResponse()->getContent());
        $session = $client->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        self::assertSame([$publishData], $session->getFlashBag()->peek('article_published'));
        if ($heading === 'Subscriptions') {
            self::assertSelectorTextContains('form[action="/subscriptions/read-all"] button', 'Mark all as read');
            self::assertSelectorNotExists('#subscription-feed-items a[rel="prev"]');
        }
    }

    public static function readerPages(): iterable
    {
        yield 'feed' => ['/subscriptions', 'Subscriptions'];
        yield 'sources' => ['/subscriptions/sources', 'Subscribed sources'];
        yield 'legacy feed' => ['/updates', 'Subscriptions'];
        yield 'legacy sources' => ['/updates/subscriptions', 'Subscribed sources'];
    }

    public function testFeedFragmentRequiresAuthentication(): void
    {
        $client = static::createClient();
        $client->request('GET', '/subscriptions/items');
        self::assertResponseRedirects('/login');
    }

    /** @dataProvider newerPageLinks */
    public function testOlderPageLinksOnePageBack(string $before, ?string $previous, string $href): void
    {
        $client = static::createClient();
        $user = $this->login($client);
        $updates = $this->createMock(UpdateRepository::class);
        $updates->expects(self::once())->method('findRecentForUser')->with($user, 26, $before)->willReturn([]);
        $updates->expects(self::once())->method('findPreviousPageCursor')->with($user, $before, 25)->willReturn($previous);
        static::getContainer()->set(UpdateRepository::class, $updates);

        $client->request('GET', '/subscriptions?before=' . $before);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains(sprintf('a[rel="prev"][href="%s"]', $href), 'Newer updates');
        self::assertSelectorNotExists('#subscription-feed-items a[rel="next"]');
    }

    public static function newerPageLinks(): iterable
    {
        yield 'second page' => ['76', null, '/subscriptions'];
        yield 'deeper page' => ['51', '76', '/subscriptions?before=76'];
    }

    public function testMarkReadRemovesOnlyTheMatchingFormWithTurbo(): void
    {
        $client = static::createClient();
        $user = $this->login($client);
        $this->expectReadToken();
        $event = new Event();
        $event->setId(str_repeat('b', 64));
        $event->setKind(30040);
        $event->setPubkey(str_repeat('c', 64));
        $event->setCreatedAt(100);
        $event->setTags([['d', 'index']]);
        $update = new Update($user, $event->getId(), $event->getKind(), $event->getPubkey(), '/e/example', new \DateTimeImmutable());
        (new \ReflectionProperty(Update::class, 'id'))->setValue($update, '23');

        $updates = $this->createMock(UpdateRepository::class);
        $updates->expects(self::once())->method('findForUser')->with($user, '23')->willReturn($update);
        $events = $this->createMock(EventRepository::class);
        $events->method('find')->with($event->getId())->willReturn($event);
        $container = static::getContainer();
        $container->set(UpdateRepository::class, $updates);
        $container->set(EventRepository::class, $events);
        $container->set(DeletedEventRepository::class, $this->createMock(DeletedEventRepository::class));
        $container->set(HiddenCoordinateRepository::class, $this->createMock(HiddenCoordinateRepository::class));
        $container->set(ContentAuthorAccessPolicy::class, $this->createMock(ContentAuthorAccessPolicy::class));
        $container->set(UserMuteListService::class, $this->createMock(UserMuteListService::class));
        $container->set(VisitRepository::class, $this->createMock(VisitRepository::class));

        $client->request('POST', '/subscriptions/read/23?before=51', ['_token' => 'read-token'], server: [
            'HTTP_ACCEPT' => TurboBundle::STREAM_MEDIA_TYPE . ', text/html',
            'HTTP_TURBO_FRAME' => 'subscription-read-23',
        ]);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', TurboBundle::STREAM_MEDIA_TYPE . '; charset=UTF-8');
        self::assertStringContainsString('action="remove" targets="[data-update-id=&quot;23&quot;] &gt; .update-item__read"', $client->getResponse()->getContent());
        self::assertNotNull($update->getReadAt());
    }

    public function testMarkAllReadStreamsTheCurrentPage(): void
    {
        $client = static::createClient();
        $user = $this->login($client);
        $this->expectReadToken();
        $updates = $this->createMock(UpdateRepository::class);
        $updates->expects(self::once())->method('markAllRead')->with($user)->willReturn(51);
        $updates->expects(self::once())->method('findRecentForUser')->with($user, 26, '51')->willReturn([]);
        $updates->expects(self::once())->method('findPreviousPageCursor')->with($user, '51', 25)->willReturn('76');
        static::getContainer()->set(UpdateRepository::class, $updates);

        $client->request('POST', '/subscriptions/read-all?before=51', ['_token' => 'read-token'], server: [
            'HTTP_ACCEPT' => TurboBundle::STREAM_MEDIA_TYPE . ', text/html',
        ]);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', TurboBundle::STREAM_MEDIA_TYPE . '; charset=UTF-8');
        self::assertStringContainsString('action="update" targets="#subscription-feed-items"', $client->getResponse()->getContent());
        self::assertStringContainsString('href="/subscriptions?before=76" rel="prev"', $client->getResponse()->getContent());
    }

    /** @dataProvider retiredPurchaseLinks */
    public function testRetiredPurchasesRedirectToFreeSubscriptions(string $method, string $path): void
    {
        $client = static::createClient();
        $client->request($method, $path);
        self::assertResponseRedirects('/subscriptions', 303);
    }

    public static function retiredPurchaseLinks(): iterable
    {
        yield 'landing' => ['GET', '/subscription/updates-pro'];
        yield 'purchase' => ['POST', '/subscription/updates-pro/subscribe/monthly'];
        yield 'renewal' => ['POST', '/subscription/updates-pro/renew/yearly'];
    }

    private function expectReadToken(): void
    {
        $csrf = $this->createMock(CsrfTokenManagerInterface::class);
        $csrf->expects(self::once())->method('isTokenValid')->with(new CsrfToken('subscription-read', 'read-token'))->willReturn(true);
        static::getContainer()->set(CsrfTokenManagerInterface::class, $csrf);
    }

    private function login(KernelBrowser $client): User
    {
        $user = new User();
        $user->setNpub((new NostrKeyService())->convertPublicKeyToBech32(str_repeat('a', 64)));
        $provider = new class implements UserProviderInterface {
            public function refreshUser(UserInterface $user): UserInterface
            {
                return $user;
            }

            public function supportsClass(string $class): bool
            {
                return $class === User::class;
            }

            public function loadUserByIdentifier(string $identifier): UserInterface
            {
                throw new \LogicException('The test supplies its reader directly.');
            }
        };
        static::getContainer()->set(UserDTOProvider::class, $provider);
        $client->loginUser($user);
        return $user;
    }
}
