<?php

declare(strict_types=1);

namespace App\Service\Reader;

use App\Entity\Event;
use App\Enum\KindsEnum;
use App\ReadModel\RedisView\PublicationIndexCandidate;
use App\Repository\EventRepository;
use App\Service\EventWorkspace\EventPreviewAccessPolicy;
use App\Service\Nostr\NostrKeyService;
use Psr\Cache\CacheException;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\User\UserInterface;

/** Bounded local publication indexes; never resolves their children. */
final readonly class PublicationIndexStream
{
    public const SOURCE_LIMIT = 200;
    private const CACHE_KEY = 'home.publications.v1';

    public function __construct(
        private EventRepository $events,
        private EventPreviewAccessPolicy $access,
        private Security $security,
        private NostrKeyService $keys,
        #[Autowire(service: 'articles.cache')] private CacheItemPoolInterface $cache,
    ) {}

    /**
     * @param array<string, true>|null $muted A mute set already resolved for this viewer, if available.
     * @return array{items: list<array<string, mixed>>, seen: array<string, true>}
     * The seen coordinates include denied revisions so a cached older revision
     * cannot replace a current restricted one.
     */
    public function load(?string $author = null, ?array $muted = null): array
    {
        $revisions = $author === null ? $this->cachedRevisions() : null;
        $revisions ??= $this->project($this->recentEvents($author));
        $seen = [];
        $candidates = [];
        foreach ($revisions as $revision) {
            if ($revision === null) {
                continue;
            }
            $coordinate = $revision->pubkey . ':30040:' . $revision->slug;
            if (isset($seen[$coordinate])) {
                continue;
            }
            $seen[$coordinate] = true;
            if (!$revision->isRestricted()) {
                $candidates[] = $revision;
            }
        }
        if ($muted === null) {
            $viewer = $this->security->getUser();
            $muted = $viewer instanceof UserInterface
                ? $this->access->inventoryMuteSet($this->keys->convertToHex($viewer->getUserIdentifier()))
                : [];
        }
        $items = [];
        foreach (array_chunk($candidates, EventPreviewAccessPolicy::INVENTORY_BATCH_SIZE) as $batch) {
            foreach ($this->access->readableInventoryEvents($batch, $muted) as $candidate) {
                $items[] = get_object_vars($candidate);
            }
        }

        return ['items' => $items, 'seen' => $seen];
    }

    public function warm(): int
    {
        $revisions = $this->project($this->recentEvents(null));
        $item = $this->cache->getItem(self::CACHE_KEY);
        $item->set($revisions)->expiresAfter(1200);
        if (!$this->cache->save($item)) {
            throw new \RuntimeException('Could not cache publication candidates.');
        }

        return count($revisions);
    }

    /** @return array<string, PublicationIndexCandidate|null>|null */
    private function cachedRevisions(): ?array
    {
        try {
            $cached = $this->cache->getItem(self::CACHE_KEY)->get();
        } catch (CacheException|\RedisException) {
            return null;
        }
        if (!is_array($cached)) {
            return null;
        }
        // The database controls both membership and order. The worker's immutable
        // signed-revision projections can be reused even as the window changes.
        $ids = $this->events->findRecentPublicationIndexIds(self::SOURCE_LIMIT);
        $ordered = array_fill_keys($ids, null);
        $missing = [];
        foreach ($ids as $id) {
            $revision = $cached[$id] ?? null;
            if ($revision instanceof PublicationIndexCandidate && $revision->getId() === strtolower($id)) {
                $ordered[$id] = $revision;
            } elseif (!array_key_exists($id, $cached) || $revision !== null) {
                $missing[] = $id;
            }
        }
        if ($missing !== []) {
            $ordered = array_replace($ordered, $this->project($this->events->findByIds($missing)));
        }
        return $ordered;
    }

    /** @return list<Event> */
    private function recentEvents(?string $author): array
    {
        $criteria = ['kind' => KindsEnum::PUBLICATION_INDEX->value];
        if ($author !== null) {
            $criteria['pubkey'] = $author;
        }
        return $this->events->findBy($criteria, ['created_at' => 'DESC', 'id' => 'ASC'], self::SOURCE_LIMIT);
    }

    /**
     * @param array<array-key, Event> $events
     * @return array<string, PublicationIndexCandidate|null>
     */
    private function project(array $events): array
    {
        $revisions = [];
        foreach ($events as $event) {
            $revisions[$event->getId()] = PublicationIndexCandidate::fromEvent($event);
        }

        return $revisions;
    }

    /** @param array<string, true> $seen */
    public static function isSuperseded(mixed $item, array $seen): bool
    {
        if (is_array($item)) {
            $pubkey = $item['pubkey'] ?? null;
            $slug = $item['slug'] ?? $item['dTag'] ?? null;
        } elseif (is_object($item)) {
            $pubkey = method_exists($item, 'getPubkey') ? $item->getPubkey() : ($item->pubkey ?? null);
            $slug = method_exists($item, 'getSlug') ? $item->getSlug() : ($item->slug ?? $item->dTag ?? null);
        } else {
            return false;
        }
        return is_string($pubkey) && is_string($slug) && isset($seen[strtolower($pubkey) . ':30040:' . $slug]);
    }
}
