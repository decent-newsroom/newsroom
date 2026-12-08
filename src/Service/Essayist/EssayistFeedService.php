<?php

declare(strict_types=1);

namespace App\Service\Essayist;

use App\Dto\UserMetadata;
use App\Entity\User;
use App\Enum\KindsEnum;
use App\Repository\EventRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\UserMuteListService;
use DecentNewsroom\NostrClientBundle\Contract\NostrClientFactoryInterface;
use Innis\Nostr\Client\Domain\Service\AuthChallengeHandlerInterface;
use Innis\Nostr\Core\Application\Port\EventHandlerInterface;
use Innis\Nostr\Core\Domain\Entity\Event;
use Innis\Nostr\Core\Domain\Entity\Filter;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use Innis\Nostr\Core\Domain\ValueObject\Protocol\RelayUrl;
use Innis\Nostr\Core\Domain\ValueObject\Protocol\SubscriptionId;
use nostriphant\NIP19\Bech32;
use Psr\Log\LoggerInterface;

use function Amp\delay;

/**
 * Reads only the Essayist relay. Failures are propagated so callers can
 * distinguish an unavailable relay or policy from a successful empty feed.
 */
class EssayistFeedService
{
    public function __construct(
        private readonly string $essayistRelayInternalUrl,
        private readonly NostrClientFactoryInterface $factory,
        private readonly EventRepository $events,
        private readonly UserMuteListService $mutes,
        private readonly ContentAuthorAccessPolicy $authors,
        private readonly RedisCacheService $metadata,
        private readonly NostrEventVerifier $verifier,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function latest(User $viewer, int $limit = 50): array
    {
        return $this->prepare($viewer, $this->query([['kinds' => [30023], 'limit' => max(1, min(100, $limit))]]), $limit);
    }

    /**
     * Read the exact relay revision referenced by a card, without projecting it.
     * A missing/replaced event is not substituted with a potentially stale local row.
     */
    public function article(User $viewer, string $eventId): ?array
    {
        if (preg_match('/^[0-9a-f]{64}$/', $eventId) !== 1) {
            return null;
        }
        $events = $this->queryRaw([['ids' => [$eventId], 'kinds' => [30023], 'limit' => 1]]);
        foreach ($events as $event) {
            if (($event['id'] ?? null) !== $eventId || ($event['kind'] ?? null) !== 30023) {
                continue;
            }
            if (!$this->verifier->verify($this->verifier->fromArray($event))) {
                $this->logger->warning('Essayist relay returned an invalid article signature', ['event_id' => $eventId]);
                continue;
            }
            $card = $this->card($event);
            if ($card === null) {
                continue;
            }
            $visible = $this->prepare($viewer, [$card], 1);
            if ($visible['articles'] === []) {
                return null;
            }
            return ['article' => $card, 'content' => (string) ($event['content'] ?? ''), 'tags' => $event['tags'] ?? [],
                'author' => $visible['authorsMetadata'][$card->pubkey] ?? null];
        }
        return null;
    }

    public function tab(User $viewer, string $tab): array
    {
        $viewerHex = $this->viewerHex($viewer);
        $follows = [];
        $topics = [];
        if ($tab !== 'topics') {
            $event = $this->events->findLatestByPubkeyAndKind($viewerHex, KindsEnum::FOLLOWS->value);
            foreach ($event?->getTags() ?? [] as $tag) {
                $key = is_array($tag) && ($tag[0] ?? null) === 'p' ? strtolower((string) ($tag[1] ?? '')) : '';
                if (PublicKey::fromHex($key) !== null) {
                    $follows[$key] = $key;
                }
            }
        }
        if ($tab !== 'follows') {
            $event = $this->events->findLatestByPubkeyAndKind($viewerHex, KindsEnum::INTERESTS->value);
            foreach ($event?->getTags() ?? [] as $tag) {
                $topic = is_array($tag) && ($tag[0] ?? null) === 't' ? strtolower(trim((string) ($tag[1] ?? ''))) : '';
                if ($topic !== '') {
                    $topics[$topic] = $topic;
                }
            }
        }

        $discussed = [];
        if ($tab === 'foryou') {
            foreach ($this->events->findRecentlyCommentedLongformCoordinates(time() - 7 * 86400, 50) as $coordinate => $time) {
                $parts = explode(':', $coordinate, 3);
                if (count($parts) === 3 && $parts[0] === '30023' && PublicKey::fromHex($parts[1]) !== null && $parts[2] !== '') {
                    $discussed[$parts[1] . ':' . $parts[2]] = $time;
                }
            }
        }

        $filters = [];
        foreach (array_chunk(array_values($follows), 1000) as $chunk) {
            $filters[] = ['kinds' => [30023], 'authors' => $chunk, 'limit' => 60];
        }
        foreach (array_chunk(array_values($topics), 1000) as $chunk) {
            $filters[] = ['kinds' => [30023], '#t' => $chunk, 'limit' => 60];
        }
        if ($discussed !== []) {
            $slugs = array_map(static fn (string $coordinate): string => explode(':', $coordinate, 2)[1], array_keys($discussed));
            $filters[] = ['kinds' => [30023], '#d' => array_values(array_unique($slugs)), 'limit' => 60];
        }

        $cards = $filters === [] ? [] : $this->query($filters);
        $labels = [];
        $merged = [];
        foreach ($cards as $card) {
            $coordinate = $card->pubkey . ':' . $card->slug;
            $sources = [];
            if (isset($follows[$card->pubkey])) {
                $sources[] = 'follows';
            }
            if (array_intersect($topics, $card->topics) !== []) {
                $sources[] = 'interests';
            }
            if (isset($discussed[$coordinate])) {
                $sources[] = 'discussed';
            }
            if ($sources === []) {
                continue;
            }
            if (!isset($merged[$coordinate]) || $card->createdAt > $merged[$coordinate]->createdAt) {
                $merged[$coordinate] = $card;
            }
            $labels[$coordinate] = $sources;
        }
        usort($merged, static function (object $a, object $b) use ($discussed): int {
            return ($discussed[$b->pubkey . ':' . $b->slug] ?? $b->createdAt->getTimestamp())
                <=> ($discussed[$a->pubkey . ':' . $a->slug] ?? $a->createdAt->getTimestamp());
        });

        $prepared = $this->prepare($viewer, $merged, 60);
        $visibleCoordinates = array_map(static fn (object $card): string => $card->pubkey . ':' . $card->slug, $prepared['articles']);
        return $prepared + [
            'followCount' => count($follows),
            'interestTags' => array_values($topics),
            'sourceLabels' => array_intersect_key($labels, array_fill_keys($visibleCoordinates, true)),
        ];
    }

    private function viewerHex(User $viewer): string
    {
        return PublicKey::fromBech32(strtolower((string) $viewer->getUserIdentifier()))?->toHex()
            ?? throw new \RuntimeException('Invalid viewer identity');
    }

    private function prepare(User $viewer, array $cards, int $limit): array
    {
        $muted = $this->mutes->getMutedPubkeysStrict($this->viewerHex($viewer));
        $pubkeys = array_values(array_unique(array_column($cards, 'pubkey')));
        $excluded = array_fill_keys(array_map('strtolower', array_merge($muted, $this->authors->suppressedPubkeys($pubkeys))), true);
        $unique = [];
        foreach ($cards as $card) {
            $coordinate = $card->pubkey . ':' . $card->slug;
            if (!isset($excluded[strtolower($card->pubkey)]) && !isset($unique[$coordinate])) {
                $unique[$coordinate] = $card;
            }
        }
        $cards = array_slice(array_values($unique), 0, max(1, min(100, $limit)));
        $pubkeys = array_values(array_unique(array_column($cards, 'pubkey')));
        $metadata = [];
        foreach ($pubkeys === [] ? [] : $this->metadata->getMultipleMetadata($pubkeys, false) as $key => $value) {
            $metadata[$key] = $value instanceof UserMetadata ? $value->toStdClass() : $value;
        }
        return ['articles' => $cards, 'authorsMetadata' => $metadata];
    }

    /** @return list<object> */
    private function query(array $filters): array
    {
        $result = [];
        foreach ($this->queryRaw($filters) as $event) {
            $card = $this->card($event);
            if ($card !== null) {
                $result[] = $card;
            }
        }
        usort($result, static fn (object $a, object $b): int => $b->createdAt <=> $a->createdAt);
        return $result;
    }

    /** @return list<array<string, mixed>> */
    private function queryRaw(array $filters): array
    {
        $relay = RelayUrl::fromString($this->essayistRelayInternalUrl);
        if ($relay === null) {
            throw new \RuntimeException('Invalid Essayist relay URL');
        }
        $client = $this->factory->create();
        $id = SubscriptionId::fromString('essayist-' . bin2hex(random_bytes(6)));
        $cards = [];
        $done = false;
        $error = null;
        $handler = new class($cards, $done, $error) implements EventHandlerInterface {
            public function __construct(private array &$cards, private bool &$done, private ?string &$error) {}
            public function handleEvent(Event $event, SubscriptionId $subscriptionId): void { $this->cards[] = $event->toArray(); }
            public function handleEose(SubscriptionId $subscriptionId): void { $this->done = true; }
            public function handleClosed(SubscriptionId $subscriptionId, string $message): void { $this->error = $message !== '' ? $message : 'Relay closed subscription'; $this->done = true; }
            public function handleNotice(RelayUrl $relayUrl, string $message): void {}
        };
        $client->setAuthHandler(new class($error, $done) implements AuthChallengeHandlerInterface {
            public function __construct(private ?string &$error, private bool &$done) {}
            public function handleAuthChallenge(RelayUrl $relayUrl, string $challenge): ?Event { $this->error = 'Relay requires authentication'; $this->done = true; return null; }
        });
        $deadline = microtime(true) + 4;
        $subscribed = false;
        try {
            $client->connect($relay, $this->factory->createDefaultConnectionConfig()->withConnectionTimeout(2)->withAutoReconnect(false));
            if (!$done) {
                $client->subscribeMultiple($relay, array_map(static fn (array $filter): Filter => Filter::fromArray($filter), $filters), $handler, $id);
                $subscribed = true;
            }
            while (!$done && microtime(true) < $deadline) {
                delay(0.1);
            }
            if (!$done || $error !== null) {
                throw new \RuntimeException($error ?? 'Essayist relay timed out before EOSE');
            }
        } finally {
            try {
                if ($subscribed) {
                    $client->unsubscribe($relay, $id);
                }
            } catch (\Throwable) {}
            try { $client->close(); } catch (\Throwable) {}
        }
        return $cards;
    }

    private function card(array $event): ?object
    {
        $pubkey = strtolower((string) ($event['pubkey'] ?? ''));
        if (($event['kind'] ?? null) !== 30023 || PublicKey::fromHex($pubkey) === null || !isset($event['created_at'])) {
            return null;
        }
        $values = ['d' => '', 'title' => '', 'summary' => '', 'image' => '', 'published_at' => null];
        $topics = [];
        foreach ($event['tags'] ?? [] as $tag) {
            if (!is_array($tag) || !isset($tag[0], $tag[1])) {
                continue;
            }
            if ($tag[0] === 't') {
                $topics[] = strtolower((string) $tag[1]);
            } elseif (array_key_exists($tag[0], $values)) {
                $values[$tag[0]] = (string) $tag[1];
            }
        }
        if ($values['d'] === '' || $values['title'] === '') {
            return null;
        }
        return (object) [
            'id' => (string) ($event['id'] ?? ''), 'pubkey' => $pubkey, 'npub' => PublicKey::fromHex($pubkey)->toBech32(),
            'slug' => $values['d'], 'title' => $values['title'],
            'summary' => $values['summary'] ?: null, 'image' => $values['image'] ?: null,
            'kind' => 30023, 'topics' => $topics,
            'createdAt' => (new \DateTimeImmutable())->setTimestamp((int) $event['created_at']),
            'publishedAt' => $values['published_at'] !== null ? (new \DateTimeImmutable())->setTimestamp((int) $values['published_at']) : null,
            'naddr' => (string) Bech32::naddr(kind: 30023, pubkey: $pubkey, identifier: $values['d'], relays: []),
        ];
    }
}
