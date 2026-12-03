<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig\Components;

use App\Dto\UserMetadata;
use App\Entity\Article;
use App\Entity\Event;
use App\Entity\User;
use App\Repository\ArticleRepository;
use App\Repository\EssayistZapClaimRepository;
use App\Repository\EventRepository;
use App\Repository\UserEntityRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Essayist\EssayistZapClaimService;
use App\Service\LNURLResolver;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\NostrSigner;
use App\Service\ProfileUpdateDispatcher;
use App\Service\QRGenerator;
use App\Service\Search\ArticleSearchInterface;
use App\Twig\Components\Atoms\FeaturedWriters;
use App\Twig\Components\Molecules\ZapButton;
use App\Twig\Components\Organisms\FollowPackList;
use App\Twig\Components\SearchComponent;
use Doctrine\ORM\EntityManagerInterface;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class PassiveMetadataReadTest extends TestCase
{
    private const PUBKEY = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** @dataProvider metadataSources */
    public function testSearchMountRestorationAndLiveSearchReadOnlyLocalMetadata(string $source): void
    {
        $security = $this->signedInSecurity();
        $storage = new TokenStorage();
        $storage->setToken($security->getToken());
        $container = new Container();
        $container->set('security.token_storage', $storage);
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requests = new RequestStack();
        $requests->push($request);
        $article = (new Article())->setPubkey(self::PUBKEY)->setSlug('local');
        $search = $this->createMock(ArticleSearchInterface::class);
        $search->expects(self::exactly(3))->method('search')->with('nostr', 12, 0)->willReturn([$article]);
        $cache = $this->metadataCache($source);
        $component = new SearchComponent($search, new NullLogger(), $requests, $cache);
        $component->setContainer($container);

        $component->mount('nostr');
        self::assertSame([$article], $component->results);
        self::assertEquals($this->expectedMetadata($source)->toStdClass(), $component->authors[self::PUBKEY]);

        $restored = new SearchComponent($search, new NullLogger(), $requests, $cache);
        $restored->setContainer($container);
        $restored->mount();
        $restored->search();

        self::assertSame([$article], $restored->results);
        self::assertEquals($component->authors, $restored->authors);
        self::assertNotNull($security->getUser());
    }

    /** @dataProvider metadataSources */
    public function testFeaturedWritersKeepLocalMetadataAndFallbacks(string $source): void
    {
        $security = $this->signedInSecurity();
        $users = $this->createMock(UserEntityRepository::class);
        $writer = $security->getUser();
        $users->expects(self::once())->method('findTopFeaturedWriters')->with(3)->willReturn([$writer]);
        $component = new FeaturedWriters($this->metadataCache($source), $users);

        $component->mount();

        self::assertCount(1, $component->writers);
        self::assertSame($writer, $component->writers[0]['user']);
        self::assertSame($writer->getUserIdentifier(), $component->writers[0]['npub']);
        self::assertSame(self::PUBKEY, $component->writers[0]['pubkey']);
        self::assertEquals($this->expectedMetadata($source)->toStdClass(), $component->writers[0]['metadata']);
    }

    /** @dataProvider metadataSources */
    public function testSignedInFollowPackListPreservesMetadataAndPackDetails(string $source): void
    {
        $event = new Event();
        $event->setPubkey(self::PUBKEY);
        $event->setCreatedAt(123);
        $event->setTags([['d', 'writers'], ['title', 'Writers'], ['p', self::PUBKEY]]);
        $events = $this->createMock(EventRepository::class);
        $events->method('findBy')->willReturn([$event]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->with(Event::class)->willReturn($events);
        $articles = $this->createMock(ArticleRepository::class);
        $articles->method('countTotalArticlesForPubkeys')->with([self::PUBKEY])->willReturn(6);
        $security = $this->signedInSecurity();
        $component = new FollowPackList($em, $articles, $this->metadataCache($source), $security);

        $packs = $component->getPacks();

        self::assertCount(1, $packs);
        self::assertSame('Writers', $packs[0]['title']);
        self::assertSame('writers', $packs[0]['dtag']);
        self::assertSame(1, $packs[0]['memberCount']);
        self::assertSame(6, $packs[0]['articleCount']);
        self::assertSame($security->getUser()->getUserIdentifier(), $packs[0]['npub']);
        $metadata = $this->expectedMetadata($source);
        self::assertSame($metadata->displayName ?? $metadata->name ?? '', $packs[0]['authorName']);
        self::assertSame($metadata->picture ?? '', $packs[0]['authorPicture']);
    }

    public function testZapRenderingAndOpeningDoNotDispatchRefresh(): void
    {
        $component = $this->zapButton($this->metadataCache('missing'));
        $component->recipientPubkey = self::PUBKEY;
        $component->recipientLud16 = 'writer@example.com';
        $component();
        $component->openDialog();
        self::assertSame('input', $component->phase);
    }

    public function testExplicitSplitInvoiceRetainsRefreshAndMissingAddressError(): void
    {
        $component = $this->zapButton($this->metadataCache('missing', explicitRefresh: true));
        $component->invoices = [[
            'recipient' => self::PUBKEY,
            'amount' => 21,
            'bolt11' => null,
            'qrSvg' => null,
        ]];
        $component->createInvoiceForSplitRecipient();

        self::assertSame('Recipient has no Lightning Address (lud16) configured', $component->invoices[0]['error']);
        self::assertSame('', $component->bolt11);
    }

    private function zapButton(RedisCacheService $cache): ZapButton
    {
        return new ZapButton(
            $this->createMock(LNURLResolver::class),
            $this->createMock(NostrSigner::class),
            $this->createMock(QRGenerator::class),
            new NullLogger(),
            $cache,
            (new \ReflectionClass(EssayistZapClaimService::class))->newInstanceWithoutConstructor(),
            $this->createMock(EssayistZapClaimRepository::class),
            $this->signedInSecurity(),
        );
    }

    public static function metadataSources(): iterable
    {
        yield 'missing profile' => ['missing'];
        yield 'Redis profile' => ['cached'];
        yield 'database profile' => ['database'];
    }

    private function metadataCache(string $source, bool $explicitRefresh = false): RedisCacheService
    {
        $pool = new ArrayAdapter();
        $users = $this->createMock(UserEntityRepository::class);
        $users->method('findOneBy')->willReturn(null);
        if ($source === 'cached') {
            $item = $pool->getItem('0_' . self::PUBKEY);
            $pool->save($item->set($this->expectedMetadata($source)));
        }
        $projectedUsers = [];
        if ($source === 'database') {
            $user = new User();
            $user->setNpub($this->npub());
            $user->setName('Local writer');
            $user->setDisplayName('Local writer');
            $user->setPicture('https://example.com/writer.jpg');
            $projectedUsers[] = $user;
        }
        $users->method('findByNpubs')->willReturn($projectedUsers);
        $dispatcher = $this->createMock(ProfileUpdateDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatchBatch');
        $dispatcher->expects($explicitRefresh ? self::once() : self::never())
            ->method('dispatch')->with(self::PUBKEY)->willReturn(true);
        $nostr = $this->createMock(NostrClient::class);

        return new RedisCacheService(
            $nostr,
            $pool,
            $this->createMock(EntityManagerInterface::class),
            new NullLogger(),
            $dispatcher,
            $users,
        );
    }

    private function expectedMetadata(string $source): UserMetadata
    {
        return $source === 'missing'
            ? UserMetadata::createDefault(self::PUBKEY)
            : new UserMetadata(
                name: $source === 'database' ? 'Local writer' : null,
                displayName: 'Local writer',
                picture: 'https://example.com/writer.jpg',
            );
    }

    private function signedInSecurity(): Security
    {
        $user = new User();
        $user->setNpub($this->npub());
        $storage = new TokenStorage();
        $storage->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_USER']));
        $container = new Container();
        $container->set('security.token_storage', $storage);

        return new Security($container);
    }

    private function npub(): string
    {
        return PublicKey::fromHex(self::PUBKEY)->toBech32();
    }
}
