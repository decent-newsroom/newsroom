<?php

declare(strict_types=1);

namespace App\Service;

use App\Bookshelf\BookshelfIndex;
use App\Entity\Event;
use App\Enum\KindsEnum;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Exception\MercuryApiException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/** Reads a chapter from the local cache or Books Elasticsearch index as a transient Event. */
class BooksChapterLookup
{
    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly LoggerInterface $logger,
        private readonly BookshelfIndex $booksIndex,
    ) {}

    public function findLocally(string $pubkey, string $identifier, bool $cacheResult = false): ?Event
    {
        $cached = $this->findCached($pubkey, $identifier);
        if ($cached !== null || !preg_match('/^[a-f0-9]{64}$/i', $pubkey) || $identifier === '') {
            return $cached;
        }

        $pubkey = strtolower($pubkey);
        try {
            foreach ($this->booksIndex->getChaptersByAuthors([$pubkey], 10, [$identifier]) as $candidate) {
                $payload = $candidate->toArray();
                $event = $this->hydrate($payload, $pubkey, $identifier);
                if ($event !== null) {
                    if ($cacheResult) {
                        $this->cacheChapter($pubkey, $identifier, $payload);
                    }
                    return $event;
                }
            }
        } catch (MercuryApiException $exception) {
            $this->logger->warning('Books index chapter lookup failed.', ['exception' => $exception]);
        }

        return null;
    }

    /** Read a previously cached Books chapter without network access or cache writes. */
    public function findCached(string $pubkey, string $identifier): ?Event
    {
        if (!preg_match('/^[a-f0-9]{64}$/i', $pubkey) || $identifier === '') {
            return null;
        }

        $pubkey = strtolower($pubkey);
        try {
            $item = $this->cache->getItem($this->cacheKey($pubkey, $identifier));
            $cached = $item->isHit() ? $item->get() : null;
            return is_array($cached) ? $this->hydrate($cached, $pubkey, $identifier) : null;
        } catch (\Throwable $e) {
            $this->logger->warning('Books chapter cache read failed.', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /** @param array<string, mixed> $chapter */
    private function cacheChapter(string $pubkey, string $identifier, array $chapter): void
    {
        try {
            $item = $this->cache->getItem($this->cacheKey($pubkey, $identifier));
            $item->set($chapter);
            $item->expiresAfter(300);
            $this->cache->save($item);
        } catch (\Throwable $e) {
            $this->logger->warning('Books chapter cache write failed.', ['exception' => $e]);
        }
    }

    private function cacheKey(string $pubkey, string $identifier): string
    {
        return 'books_chapter_' . hash('sha256', $pubkey . ':' . $identifier);
    }

    /** @param array<string, mixed> $event */
    private function hydrate(array $event, string $pubkey, string $identifier): ?Event
    {
        if (($event['kind'] ?? null) !== KindsEnum::PUBLICATION_CONTENT->value
            || ($event['pubkey'] ?? null) !== $pubkey
            || !is_string($event['id'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/i', $event['id'])
            || !is_string($event['content'] ?? null)
            || !is_numeric($event['created_at'] ?? null)
            || !is_string($event['sig'] ?? null)
            || !is_array($event['tags'] ?? null)) {
            return null;
        }

        $hasIdentifier = false;
        foreach ($event['tags'] as $tag) {
            if (is_array($tag) && ($tag[0] ?? null) === 'd' && ($tag[1] ?? null) === $identifier) {
                $hasIdentifier = true;
                break;
            }
        }
        if (!$hasIdentifier) {
            return null;
        }

        $chapter = new Event();
        $chapter->setId($event['id']);
        $chapter->setKind(KindsEnum::PUBLICATION_CONTENT->value);
        $chapter->setPubkey($pubkey);
        $chapter->setContent($event['content']);
        $chapter->setCreatedAt((int) $event['created_at']);
        $chapter->setTags($event['tags']);
        $chapter->setSig($event['sig']);
        $chapter->setDTag($identifier);

        return $chapter;
    }
}
