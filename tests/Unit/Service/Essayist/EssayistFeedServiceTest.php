<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Essayist;

use App\Entity\Event as StoredEvent;
use App\Entity\User;
use App\Enum\KindsEnum;
use App\Repository\EventRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Essayist\EssayistFeedService;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\UserMuteListService;
use DecentNewsroom\NostrClientBundle\Contract\NostrClientFactoryInterface;
use Innis\Nostr\Client\Application\Port\NostrClientInterface;
use Innis\Nostr\Client\Domain\ValueObject\ConnectionConfig;
use Innis\Nostr\Core\Application\Port\EventHandlerInterface;
use Innis\Nostr\Core\Domain\Entity\Event;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use Innis\Nostr\Core\Domain\ValueObject\Protocol\RelayUrl;
use Innis\Nostr\Core\Domain\ValueObject\Protocol\SubscriptionId;
use PHPUnit\Framework\TestCase;

final class EssayistFeedServiceTest extends TestCase
{
    private const VIEWER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const AUTHOR = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const MUTED = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
    private const BANNED = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

    public function testLatestReadsOnlyRelayAndFiltersMutedAndSuppressed(): void
    {
        [$service, $client, $events, $mutes, $access, $cache] = $this->service();
        $events->expects(self::never())->method('findLatestByPubkeyAndKind');
        $mutes->method('getMutedPubkeysStrict')->with(self::VIEWER)->willReturn([strtoupper(self::MUTED)]);
        $access->method('suppressedPubkeys')->willReturn([self::BANNED]);
        $cache->expects(self::once())->method('getMultipleMetadata')->with([self::AUTHOR], false)->willReturn([]);
        $this->respond($client, [
            $this->article(self::AUTHOR, 'ok'), $this->article(self::MUTED, 'muted'), $this->article(self::BANNED, 'banned'),
        ]);
        $result = $service->latest($this->viewer());
        self::assertCount(1, $result['articles']);
        self::assertSame('ok', $result['articles'][0]->slug);
    }

    /** @dataProvider tabs */
    public function testPersonalizedFiltersAndCoordinates(string $tab): void
    {
        [$service, $client, $events] = $this->service();
        $events->method('findLatestByPubkeyAndKind')->willReturnCallback(static function (string $pubkey, int $kind): ?StoredEvent {
            $event = new StoredEvent();
            $event->setTags($kind === KindsEnum::FOLLOWS->value ? [['p', self::AUTHOR]] : [['t', 'Science']]);
            return $event;
        });
        $events->method('findRecentlyCommentedLongformCoordinates')->willReturn(['30023:' . self::AUTHOR . ':same' => time()]);
        $client->method('subscribeMultiple')->willReturnCallback(function ($relay, array $filters, EventHandlerInterface $handler, SubscriptionId $id) use ($tab): SubscriptionId {
            $filters = array_map(static fn ($filter): array => $filter->toArray(), $filters);
            self::assertCount($tab === 'foryou' ? 3 : 1, $filters);
            if ($tab !== 'topics') {
                self::assertSame([self::AUTHOR], $filters[0]['authors']);
            }
            if ($tab !== 'follows') {
                self::assertSame(['science'], $filters[$tab === 'topics' ? 0 : 1]['#t']);
            }
            foreach ([$this->article(self::AUTHOR, 'same'), $this->article(self::BANNED, 'same')] as $article) {
                $handler->handleEvent($article, $id);
            }
            $handler->handleEose($id);
            return $id;
        });
        $data = $service->tab($this->viewer(), $tab);
        self::assertSame('same', $data['articles'][0]->slug);
        if ($tab === 'foryou') {
            self::assertSame(['follows', 'interests', 'discussed'], $data['sourceLabels'][self::AUTHOR . ':same']);
            self::assertNotContains('discussed', $data['sourceLabels'][self::BANNED . ':same']);
        }
    }

    public function tabs(): array { return [['foryou'], ['follows'], ['topics']]; }

    public function testClosedRelayIsNotAValidEmptyFeed(): void
    {
        [$service, $client] = $this->service();
        $client->method('subscribeMultiple')->willReturnCallback(static function ($relay, $filters, EventHandlerInterface $handler, SubscriptionId $id): SubscriptionId {
            $handler->handleClosed($id, 'relay denied request');
            return $id;
        });
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('relay denied request');
        $service->latest($this->viewer());
    }

    public function testMutePolicyFailureDoesNotReturnCards(): void
    {
        [$service, $client, , $mutes] = $this->service();
        $mutes->method('getMutedPubkeysStrict')->willThrowException(new \RuntimeException('mute policy failed'));
        $this->respond($client, [$this->article(self::AUTHOR, 'ok')]);
        $this->expectExceptionMessage('mute policy failed');
        $service->latest($this->viewer());
    }

    public function testSuccessfulEmptyRelayIsNotAnError(): void
    {
        [$service, $client] = $this->service();
        $this->respond($client, []);
        self::assertSame([], $service->latest($this->viewer())['articles']);
    }

    public function testExactRevisionDoesNotUseLocalRowsAndRefusesMutedContent(): void
    {
        [$service, $client, $events, $mutes, , , $signer] = $this->service();
        $signer->method('verify')->willReturn(true);
        $events->expects(self::never())->method('findLatestByPubkeyAndKind');
        $mutes->method('getMutedPubkeysStrict')->willReturn([self::AUTHOR]);
        $article = $this->article(self::AUTHOR, 'ok');
        $id = $article->toArray()['id'];
        $client->method('subscribeMultiple')->willReturnCallback(static function ($relay, array $filters, EventHandlerInterface $handler, SubscriptionId $subscriptionId) use ($article, $id): SubscriptionId {
            self::assertSame([$id], $filters[0]->toArray()['ids']);
            $handler->handleEvent($article, $subscriptionId);
            $handler->handleEose($subscriptionId);
            return $subscriptionId;
        });
        self::assertNull($service->article($this->viewer(), $id));
    }

    public function testVerifierFailurePropagatesRatherThanAppearingMissing(): void
    {
        [$service, $client, , , , , $signer] = $this->service();
        $signer->method('verify')->willThrowException(new \RuntimeException('verification failed'));
        $article = $this->article(self::AUTHOR, 'ok');
        $this->respond($client, [$article]);
        $this->expectExceptionMessage('verification failed');
        $service->article($this->viewer(), $article->toArray()['id']);
    }

    public function testSuppressedAuthorCannotBeReadByDirectLink(): void
    {
        [$service, $client, , , $authors, , $signer] = $this->service();
        $signer->method('verify')->willReturn(true);
        $authors->method('suppressedPubkeys')->willReturn([self::AUTHOR]);
        $article = $this->article(self::AUTHOR, 'ok');
        $this->respond($client, [$article]);
        self::assertNull($service->article($this->viewer(), $article->toArray()['id']));
    }

    private function service(): array
    {
        $client = $this->createMock(NostrClientInterface::class);
        $client->expects(self::once())->method('connect')->with(
            self::callback(static fn (RelayUrl $url): bool => (string) $url === 'ws://essayist:7779'),
            self::callback(static fn (ConnectionConfig $config): bool => $config->getConnectionTimeoutSeconds() === 2 && !$config->isAutoReconnect()),
        );
        $factory = $this->createMock(NostrClientFactoryInterface::class);
        $factory->method('create')->willReturn($client);
        $factory->method('createDefaultConnectionConfig')->willReturn(new ConnectionConfig());
        $events = $this->createMock(EventRepository::class);
        $mutes = $this->createMock(UserMuteListService::class);
        $access = $this->createMock(ContentAuthorAccessPolicy::class);
        $cache = $this->createMock(RedisCacheService::class);
        $signer = $this->createMock(\App\Service\Nostr\NostrSigner::class);
        return [new EssayistFeedService('ws://essayist:7779', $factory, $events, $mutes, $access, $cache, new \App\Service\Nostr\NostrEventVerifier($signer), new \Psr\Log\NullLogger()), $client, $events, $mutes, $access, $cache, $signer];
    }

    private function respond(NostrClientInterface $client, array $articles): void
    {
        $client->method('subscribeMultiple')->willReturnCallback(static function ($relay, array $filters, EventHandlerInterface $handler, SubscriptionId $id) use ($articles): SubscriptionId {
            self::assertNotEmpty($filters);
            foreach ($articles as $article) {
                $handler->handleEvent($article, $id);
            }
            $handler->handleEose($id);
            return $id;
        });
    }

    private function article(string $author, string $slug): Event
    {
        return Event::fromArray(['pubkey' => $author, 'created_at' => 123, 'kind' => 30023,
            'tags' => [['d', $slug], ['title', 'Essay'], ['t', 'science']], 'content' => '']);
    }

    private function viewer(): User
    {
        $user = new User();
        $user->setNpub(PublicKey::fromHex(self::VIEWER)->toBech32());
        return $user;
    }
}
