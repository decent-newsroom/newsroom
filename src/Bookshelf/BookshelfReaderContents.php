<?php

declare(strict_types=1);

namespace App\Bookshelf;

use App\Entity\Event;
use App\Repository\EventRepository;
use App\Repository\HiddenCoordinateRepository;
use App\Service\EventWorkspace\EventWorkspaceScopePolicy;
use App\Service\Reader\ContentAuthorAccessPolicy;
use Composer\InstalledVersions;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Exception\MercuryApiException;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Model\MercuryEvent;
use Psr\Cache\CacheException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Reconstructs a continuous reader from the signed order of publication indexes. */
final readonly class BookshelfReaderContents
{
    private const MAX_ENTRIES = 500;
    public const PAGE_SIZE = 5;
    public const MAX_PAGES = self::MAX_ENTRIES / self::PAGE_SIZE;
    private const MAX_DEPTH = 6;
    private const TARGET_BATCH_SIZE = 100;
    private const BODY_CACHE_TTL = 30 * 86400;

    public function __construct(
        private EventRepository $events,
        private ContentAuthorAccessPolicy $authors,
        private HiddenCoordinateRepository $hidden,
        private LoggerInterface $logger,
        private BookshelfIndex $booksIndex,
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cache = new NullAdapter(),
        private ?BookshelfReaderArticles $articles = null,
    ) {}

    public function source(string $id): ?object
    {
        $cached = $this->cachedEvent('event:' . $id);
        if ($cached !== null && $cached->id === $id && $cached->kind === 30040) {
            return $cached;
        }
        $local = $this->events->findByIds([$id])[$id] ?? null;
        if ($local instanceof Event && $local->getId() === $id && $local->getKind() === 30040) {
            return $this->wireEvent($local);
        }
        try {
            $event = $this->booksIndex->getEvent($id);
            if ($event !== null && $event->id === $id && $event->kind === 30040) {
                return (object) $event->toArray();
            }
        } catch (MercuryApiException $exception) {
            $this->logger->warning('Could not read the bookshelf index from Elasticsearch.', ['exception' => $exception]);
        }

        return null;
    }

    public function hasNestedIndexes(object $source): bool
    {
        foreach ($this->references($source) as $reference) {
            if ($reference['kind'] === 30040) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve an index by following occurrence positions from the exact root.
     * Every ancestor and target is reauthorized on each request.
     *
     * @param list<int> $path
     * @param list<string> $boundRevisions exact IDs for already opened ancestors
     * @param list<string> $resolvedRevisions
     */
    public function indexAtPath(object $root, array $path, array $boundRevisions = [], ?array &$resolvedRevisions = null): ?object
    {
        $resolvedRevisions = [];
        $revisions = $pendingVisibility = [];
        $source = $this->followIndexPath($root, $path, $boundRevisions, $revisions, $pendingVisibility);
        if ($source === null || $this->blockedCoordinates($pendingVisibility) !== []) {
            return null;
        }

        $resolvedRevisions = $revisions;
        return $source;
    }

    /**
     * @param list<int> $path
     * @param list<string> $boundRevisions
     * @param list<string> $resolvedRevisions
     * @param array<string, string> $pendingVisibility Coordinates and authors awaiting one visibility check
     */
    private function followIndexPath(
        object $root,
        array $path,
        array $boundRevisions,
        array &$resolvedRevisions,
        array &$pendingVisibility,
    ): ?object {
        $rootCoordinate = $this->publicCoordinate($root);
        if ($rootCoordinate === null || count($path) >= self::MAX_DEPTH || count($boundRevisions) > count($path)) {
            return null;
        }
        $source = $root;
        $ancestors = [$rootCoordinate];
        $pendingVisibility[$rootCoordinate] = strtolower($root->pubkey);
        foreach ($path as $index => $position) {
            $reference = array_slice($this->references($source), 0, self::MAX_ENTRIES, true)[$position] ?? null;
            if ($reference === null || $reference['kind'] !== 30040 || $reference['invalid']
                || in_array($reference['coordinate'], $ancestors, true)) {
                return null;
            }
            if (isset($boundRevisions[$index])) {
                $bound = $boundRevisions[$index];
                if (preg_match('/^[0-9a-f]{64}$/D', $bound) !== 1
                    || ($reference['pin'] !== null && $reference['pin'] !== $bound)) {
                    return null;
                }
                $reference['pin'] = $bound;
                $reference['key'] = $reference['coordinate'] . "\0" . $bound;
            }
            $pendingVisibility[$reference['coordinate']] = $reference['pubkey'];
            if ($this->blockedCoordinates($pendingVisibility) !== []) {
                return null;
            }
            $pendingVisibility = [];
            $source = $this->targets([$reference])[$reference['key']] ?? null;
            if ($source === null || $this->publicCoordinate($source) === null) {
                return null;
            }
            $resolvedRevisions[] = strtolower($source->id);
            $ancestors[] = $reference['coordinate'];
        }
        return $source;
    }

    /** @return array{title: ?string, summary: ?string} */
    public function indexMetadata(object $source): array
    {
        $tags = is_array($source->tags ?? null) ? $source->tags : [];
        return ['title' => $this->tag($tags, 'title'), 'summary' => $this->tag($tags, 'summary')];
    }

    /** @return array{entries: list<array<string, mixed>>, hasNext: bool, truncated: bool} */
    public function outline(object $source): array
    {
        $key = 'outline:v2:' . $source->id;
        $cached = $this->cacheRead($key);
        if (is_array($cached)) {
            return $cached;
        }
        $references = $this->references($source);
        $entries = [];
        foreach (array_slice($references, 0, self::MAX_ENTRIES) as $reference) {
            $entries[] = [
                'position' => $reference['position'],
                'kind' => $reference['kind'],
                'title' => $reference['identifier'],
                'invalid' => $reference['invalid'],
            ];
        }

        return ['entries' => $entries, 'hasNext' => false, 'truncated' => count($references) > self::MAX_ENTRIES];
    }

    /** @param callable(): string $render */
    public function renderedBody(string $eventId, string $content, callable $render): string
    {
        $renderer = InstalledVersions::getReference('decent-newsroom/asciidoc-html');
        $key = $this->cacheKey('html:v2:' . $renderer . ':' . $eventId . ':' . hash('sha256', $content));
        $item = null;
        try {
            $item = $this->cache->getItem($key);
            if ($item->isHit() && is_string($cached = $item->get())) {
                return $cached;
            }
        } catch (CacheException $exception) {
            $this->logger->warning('Bookshelf body cache read failed.', ['exception' => $exception]);
        }

        $html = $render();
        if ($item !== null) {
            try {
                $item->set($html)->expiresAfter(self::BODY_CACHE_TTL);
                if (!$this->cache->save($item)) {
                    $this->logger->warning('Could not cache the rendered Bookshelf body.');
                }
            } catch (CacheException $exception) {
                $this->logger->warning('Bookshelf body cache write failed.', ['exception' => $exception]);
            }
        }

        return $html;
    }

    /** @return array<string, mixed>|null */
    public function chapter(object $source, int $position): ?array
    {
        return $this->resolveChapter($source, $position, []);
    }

    /**
     * @param list<int> $path
     * @param list<string> $boundRevisions
     * @return array<string, mixed>|null
     */
    public function chapterAtPath(object $root, array $path, array $boundRevisions, int $position): ?array
    {
        $resolvedRevisions = $pendingVisibility = [];
        $source = $this->followIndexPath($root, $path, $boundRevisions, $resolvedRevisions, $pendingVisibility);
        if ($source === null) {
            return null;
        }
        if ($position === -1) {
            return $this->blockedCoordinates($pendingVisibility) === []
                ? ['id' => $source->id, 'available' => true, 'content' => (string) ($source->content ?? '')]
                : null;
        }

        return $this->resolveChapter($source, $position, $pendingVisibility);
    }

    /**
     * @param array<string, string> $pendingVisibility
     * @return array<string, mixed>|null
     */
    private function resolveChapter(object $source, int $position, array $pendingVisibility): ?array
    {
        $reference = array_slice($this->references($source), 0, self::MAX_ENTRIES, true)[$position] ?? null;
        if ($reference === null || $reference['kind'] !== 30041 || $reference['invalid']) {
            return null;
        }

        $pendingVisibility[$reference['coordinate']] = $reference['pubkey'];
        if ($this->blockedCoordinates($pendingVisibility) !== []) {
            return null;
        }

        $target = $this->targets([$reference])[$reference['key']] ?? null;
        if ($target === null || $this->publicCoordinate($target) === null) {
            return null;
        }

        return [
            'id' => $target->id,
            'available' => true,
            'title' => $this->tag($target->tags ?? [], 'title') ?? $reference['identifier'],
            'summary' => $this->tag($target->tags ?? [], 'summary'),
            'content' => (string) ($target->content ?? ''),
        ];
    }

    /**
     * Return one bounded page of direct children, including nested index titles.
     *
     * @return array{entries: list<array<string, mixed>>, page: int, hasNext: bool, truncated: bool}
     */
    public function childrenPage(object $source, int $page): array
    {
        $references = $this->references($source);
        $selected = array_slice($references, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        return ['entries' => $this->directEntries($selected), 'page' => $page,
            'hasNext' => $page < self::MAX_PAGES && count($references) > $page * self::PAGE_SIZE,
            'truncated' => $page === self::MAX_PAGES && count($references) > self::MAX_ENTRIES];
    }

    /** @return array{entries: list<array<string, mixed>>, truncated: bool} */
    public function level(object $source): array
    {
        $references = $this->references($source);

        return [
            'entries' => $this->directEntries(array_slice($references, 0, self::MAX_ENTRIES)),
            'truncated' => count($references) > self::MAX_ENTRIES,
        ];
    }

    /** @return array<string, mixed>|null */
    public function entry(object $source, int $position): ?array
    {
        $reference = array_slice($this->references($source), 0, self::MAX_ENTRIES, true)[$position] ?? null;
        if ($reference === null) {
            return null;
        }

        return $this->directEntries([$reference])[0] ?? null;
    }

    /** @param list<array<string, mixed>> $selected @return list<array<string, mixed>> */
    private function directEntries(array $selected): array
    {
        $valid = array_filter($selected, static fn (array $ref): bool => !$ref['invalid']);
        $blocked = $this->blockedCoordinates(array_column($valid, 'pubkey', 'coordinate'));
        $visible = array_values(array_filter($valid, static fn (array $ref): bool => !isset($blocked[$ref['coordinate']])));
        $targets = array_filter($this->targets($visible), fn (object $event): bool => $this->publicCoordinate($event) !== null);
        $articles = $this->articles?->resolve($visible) ?? [];
        $entries = [];
        foreach ($selected as $ref) {
            $event = $targets[$ref['key']] ?? null;
            $article = $articles[$ref['key']] ?? null;
            $tags = is_object($event) && is_array($event->tags ?? null) ? $event->tags : [];
            $entries[] = [
                'position' => $ref['position'], 'kind' => $ref['kind'],
                'title' => $article['title'] ?? ($event === null ? $ref['identifier'] : ($this->tag($tags, 'title') ?? $ref['identifier'])),
                'summary' => $article['summary'] ?? ($event === null ? null : $this->tag($tags, 'summary')),
                'available' => $event !== null || $article !== null, 'invalid' => $ref['invalid'],
                'fetchCoordinate' => !$ref['invalid'] && !isset($blocked[$ref['coordinate']]) ? $ref['coordinate'] : null,
                'fetchPin' => $ref['pin'], 'fetchRelay' => $ref['relay'],
                'author' => $ref['pubkey'],
                'content' => $article['content'] ?? ($event !== null && $ref['kind'] === 30041 ? (string) ($event->content ?? '') : null),
                'id' => $article['id'] ?? $event->id ?? null,
                'event' => $event !== null && !in_array($ref['kind'], [30023, 30040, 30041], true) ? $event : null,
            ];
            if ($article !== null) {
                $entries[array_key_last($entries)]['html'] = $article['html'];
            }
        }
        return $entries;
    }

    /**
     * @param array<string, mixed> $book
     * @return array<string, mixed>
     */
    public function expand(array $book, object $source): array
    {
        $rootCoordinate = $this->coordinate($source);
        if ($rootCoordinate === null || !$this->hasNestedIndexes($source)) {
            return $book;
        }
        if ($this->readableTargets(['root' => $source]) === []) {
            throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
        }

        // The nodes form a tree of occurrences, not a set of unique coordinates.
        $nodes = [];
        $frontier = [['event' => $source, 'parent' => null, 'path' => [$rootCoordinate]]];
        $truncated = false;
        for ($depth = 1; $frontier !== [] && $depth <= self::MAX_DEPTH; ++$depth) {
            $pending = [];
            foreach ($frontier as $parent) {
                foreach ($this->references($parent['event']) as $reference) {
                    if (count($nodes) + count($pending) >= self::MAX_ENTRIES) {
                        $truncated = true;
                        break 2;
                    }
                    $pending[] = ['reference' => $reference, 'parent' => $parent['parent'], 'path' => $parent['path']];
                }
            }
            $targets = $this->readableTargets($this->targets(array_column($pending, 'reference')));
            $frontier = [];
            foreach ($pending as $item) {
                $ref = $item['reference'];
                $event = $targets[$ref['key']] ?? null;
                $cycle = $ref['kind'] === 30040 && in_array($ref['coordinate'], $item['path'], true);
                $available = !$cycle && $event !== null;
                $nodeId = count($nodes);
                $nodes[] = [
                    'parent' => $item['parent'],
                    'reference' => $ref,
                    'event' => $available ? $event : null,
                    'depth' => $depth,
                ];
                if ($available && $ref['kind'] === 30040) {
                    if ($depth === self::MAX_DEPTH) {
                        $truncated = $truncated || $this->references($event) !== [];
                    } else {
                        $frontier[] = ['event' => $event, 'parent' => $nodeId, 'path' => [...$item['path'], $ref['coordinate']]];
                    }
                }
            }
        }

        $children = [];
        foreach ($nodes as $id => $node) {
            $children[$node['parent'] ?? -1][] = $id;
        }
        $chapters = [];
        $walk = function (int $parent) use (&$walk, &$chapters, $children, $nodes): void {
            foreach ($children[$parent] ?? [] as $id) {
                $node = $nodes[$id];
                $ref = $node['reference'];
                $event = $node['event'];
                $tags = is_object($event) && is_array($event->tags ?? null) ? $event->tags : [];
                $chapters[] = [
                    'coordinate' => $ref['coordinate'], 'pubkey' => $ref['pubkey'],
                    'identifier' => $ref['identifier'], 'relay' => $ref['relay'], 'eventId' => $ref['pin'],
                    'position' => count($chapters) + 1, 'depth' => $node['depth'], 'kind' => $ref['kind'],
                    'available' => $event !== null,
                    'title' => $event === null ? $ref['identifier'] : ($this->tag($tags, 'title') ?? $ref['identifier']),
                    'summary' => $event === null ? null : $this->tag($tags, 'summary'),
                    'content' => $event === null ? null : (string) ($event->content ?? ''),
                    'id' => $event->id ?? null, 'createdAt' => $event->created_at ?? null,
                ];
                $walk($id);
            }
        };
        $walk(-1);
        $book['chapters'] = $chapters;
        $book['chapterCount'] = count($chapters);
        $book['availableChapterCount'] = count(array_filter($chapters, static fn (array $chapter): bool => $chapter['available']));
        $book['missingChapterCount'] = count($chapters) - $book['availableChapterCount'];
        $book['truncated'] = $truncated;

        return $book;
    }

    /** @return array<int, array{position: int, kind: int, coordinate: string, pubkey: string, identifier: string, relay: ?string, pin: ?string, key: string, invalid: bool}> */
    private function references(object $event): array
    {
        $key = is_string($event->id ?? null) && preg_match('/^[0-9a-f]{64}$/iD', $event->id) === 1
            ? 'references:v3:' . strtolower($event->id) : null;
        $cached = $key === null ? null : $this->cacheRead($key);
        if (is_array($cached)) {
            return $cached;
        }

        $refs = [];
        $position = -1;
        foreach (is_array($event->tags ?? null) ? $event->tags : [] as $tag) {
            ++$position;
            if (!is_array($tag) || ($tag[0] ?? null) !== 'a' || !is_string($tag[1] ?? null)) {
                continue;
            }
            $parts = explode(':', $tag[1], 3);
            if ($parts[0] === '' || !ctype_digit($parts[0]) || strlen($parts[0]) > 5 || (int) $parts[0] > 65535) {
                continue;
            }
            $validAddress = count($parts) === 3 && preg_match('/^[0-9a-f]{64}$/iD', $parts[1]) === 1;
            $pubkey = strtolower($parts[1] ?? '');
            $identifier = $parts[2] ?? $tag[1];
            $coordinate = $validAddress ? $parts[0] . ':' . $pubkey . ':' . $identifier : $tag[1];
            $rawPin = array_key_exists(3, $tag) ? $tag[3] : '';
            $invalid = !$validAddress || !is_string($rawPin) || ($rawPin !== '' && preg_match('/^[0-9a-f]{64}$/iD', $rawPin) !== 1);
            $pin = !$invalid && $rawPin !== '' ? strtolower($rawPin) : null;
            $relay = is_string($tag[2] ?? null) && in_array(parse_url($tag[2], PHP_URL_SCHEME), ['ws', 'wss'], true)
                && parse_url($tag[2], PHP_URL_HOST) ? $tag[2] : null;
            $refs[$position] = [
                'position' => $position, 'kind' => (int) $parts[0], 'coordinate' => $coordinate, 'pubkey' => $pubkey,
                'identifier' => $identifier, 'relay' => $relay, 'pin' => $pin, 'invalid' => $invalid,
                'key' => $coordinate . "\0" . ($invalid ? 'invalid' : ($pin ?? 'latest')),
            ];
        }
        return $refs;
    }

    /**
     * @param list<array<string, mixed>> $refs
     * @return array<string, object>
     */
    private function targets(array $refs): array
    {
        $addresses = $pinned = [];
        $generic = [];
        foreach ($refs as $ref) {
            if ($ref['invalid'] || $ref['kind'] === 30023) {
                continue;
            }
            if (!in_array($ref['kind'], [30040, 30041], true)) {
                $generic[] = $ref;
                continue;
            }
            if ($ref['pin'] === null) {
                $addresses[$ref['kind']][$ref['key']] = $ref;
            } else {
                $pinned[$ref['kind']][$ref['key']] = $ref;
            }
        }

        $result = [];
        // Other addressable kinds can be present in the local event store even
        // though the Books index only indexes publications and chapters.
        foreach (array_chunk($generic, self::TARGET_BATCH_SIZE) as $batch) {
            $ids = array_values(array_filter(array_column($batch, 'pin')));
            $coordinates = array_column(array_filter($batch, static fn (array $ref): bool => $ref['pin'] === null), 'coordinate');
            $local = ($ids === [] ? [] : $this->events->findByIds($ids))
                + ($coordinates === [] ? [] : $this->events->findByCoordinates($coordinates));
            $result += $this->matchTargets($batch, array_map($this->wireEvent(...), array_values($local)));
        }
        foreach ($pinned as $kind => $references) {
            foreach (array_chunk($references, self::TARGET_BATCH_SIZE) as $batch) {
                $ids = array_values(array_unique(array_column($batch, 'pin')));
                $events = $this->indexEvents(fn (): array => $kind === 30040
                    ? $this->booksIndex->getPublicationEventsByIds($ids)
                    : $this->booksIndex->getEventsByIds($ids));
                $result += $this->matchTargets($batch, $events);
            }
        }
        foreach ($addresses as $kind => $references) {
            foreach (array_chunk($references, self::TARGET_BATCH_SIZE) as $batch) {
                $coordinates = array_map(static fn (array $ref): array => [
                    'pubkey' => $ref['pubkey'],
                    'identifier' => $ref['identifier'],
                ], $batch);
                $events = $this->indexEvents(fn (): array => $kind === 30040
                    ? $this->booksIndex->getPublicationRevisions($coordinates)
                    : $this->booksIndex->getChapterRevisions($coordinates));
                $result += $this->matchTargets($batch, $events);
            }
        }

        // Browser-enriched publications and chapters are stored locally; they
        // do not have to be present in the external Books index.
        $missing = array_values(array_filter($refs, static fn (array $ref): bool =>
            !$ref['invalid'] && in_array($ref['kind'], [30040, 30041], true) && !isset($result[$ref['key']])
        ));
        foreach (array_chunk($missing, self::TARGET_BATCH_SIZE) as $batch) {
            $ids = array_values(array_filter(array_column($batch, 'pin')));
            $coordinates = array_column(array_filter($batch, static fn (array $ref): bool => $ref['pin'] === null), 'coordinate');
            $local = ($ids === [] ? [] : $this->events->findByIds($ids))
                + ($coordinates === [] ? [] : $this->events->findByCoordinates($coordinates));
            $result += $this->matchTargets($batch, array_map($this->wireEvent(...), array_values($local)));
        }

        return $result;
    }

    private function cachedEvent(string $key): ?object
    {
        $cached = $this->cacheRead($key);
        return is_array($cached) && isset($cached['id'], $cached['kind'], $cached['pubkey'], $cached['tags'], $cached['created_at'])
            ? (object) $cached : null;
    }

    private function cacheRead(string $key): mixed
    {
        try {
            $item = $this->cache->getItem($this->cacheKey($key));
            return $item->isHit() ? $item->get() : null;
        } catch (CacheException $exception) {
            $this->logger->warning('Bookshelf reader cache read failed.', ['exception' => $exception]);
            return null;
        }
    }

    private function cacheKey(string $key): string
    {
        return 'bookshelf_reader_v1_' . hash('sha256', $key);
    }

    /** @param callable(): list<MercuryEvent> $read @return list<object> */
    private function indexEvents(callable $read): array
    {
        try {
            return array_map(static fn (MercuryEvent $event): object => (object) $event->toArray(), $read());
        } catch (MercuryApiException $exception) {
            $this->logger->warning('Could not read bookshelf contents from Elasticsearch.', ['exception' => $exception]);
            return [];
        }
    }

    /**
     * @param list<array<string, mixed>> $refs
     * @param list<object> $events
     * @return array<string, object>
     */
    private function matchTargets(array $refs, array $events): array
    {
        $result = [];
        foreach ($events as $event) {
            $coordinate = $this->coordinate($event);
            if ($coordinate === null || !is_string($event->id ?? null)) {
                continue;
            }
            foreach ($refs as $ref) {
                if ($ref['invalid'] || $ref['coordinate'] !== $coordinate
                    || ($ref['pin'] !== null && $ref['pin'] !== strtolower($event->id))) {
                    continue;
                }
                $current = $result[$ref['key']] ?? null;
                if ($current === null || ($event->created_at ?? 0) > ($current->created_at ?? 0)
                    || (($event->created_at ?? 0) === ($current->created_at ?? 0) && strcmp($event->id, $current->id) < 0)) {
                    $result[$ref['key']] = $event;
                }
            }
        }
        return $result;
    }

    private function coordinate(object $event): ?string
    {
        $kind = $event->kind ?? null;
        $pubkey = $event->pubkey ?? null;
        $identifier = $this->tag(is_array($event->tags ?? null) ? $event->tags : [], 'd');
        if (!is_int($kind) || $kind < 30000 || $kind >= 40000 || $kind === 30024 || !is_string($pubkey)
            || preg_match('/^[0-9a-f]{64}$/iD', $pubkey) !== 1 || $identifier === null) {
            return null;
        }
        return $kind . ':' . strtolower($pubkey) . ':' . $identifier;
    }

    private function wireEvent(Event $event): object
    {
        return (object) [
            'id' => $event->getId(), 'kind' => $event->getKind(), 'pubkey' => $event->getPubkey(),
            'created_at' => $event->getCreatedAt(), 'tags' => $event->getTags(), 'content' => $event->getContent(),
        ];
    }

    /**
     * @param array<string, object> $targets
     * @return array<string, object>
     */
    private function readableTargets(array $targets): array
    {
        $candidates = $pubkeysByCoordinate = [];
        foreach ($targets as $key => $event) {
            $coordinate = $this->publicCoordinate($event);
            if ($coordinate === null) {
                continue;
            }
            $candidates[$key] = [$event, $coordinate];
            $pubkeysByCoordinate[$coordinate] = strtolower($event->pubkey);
        }
        $blocked = $this->blockedCoordinates($pubkeysByCoordinate);
        $readable = [];
        foreach ($candidates as $key => [$event, $coordinate]) {
            if (!isset($blocked[$coordinate])) {
                $readable[$key] = $event;
            }
        }
        return $readable;
    }

    /**
     * @param array<string, string> $pubkeysByCoordinate
     * @return array<string, true>
     */
    private function blockedCoordinates(array $pubkeysByCoordinate): array
    {
        if ($pubkeysByCoordinate === []) {
            return [];
        }

        $pubkeys = array_values(array_unique($pubkeysByCoordinate));
        $suppressed = array_fill_keys($this->authors->suppressedPubkeys($pubkeys), true);
        $blocked = array_fill_keys($this->hidden->findHiddenCoordinates(array_keys($pubkeysByCoordinate)), true);
        foreach ($pubkeysByCoordinate as $coordinate => $pubkey) {
            if (isset($suppressed[$pubkey])) {
                $blocked[$coordinate] = true;
            }
        }

        return $blocked;
    }

    public function publicCoordinate(object $event): ?string
    {
        $coordinate = $this->coordinate($event);
        $tags = is_array($event->tags ?? null) ? $event->tags : [];
        if ($coordinate === null || !is_string($event->id ?? null)
            || preg_match('/^[0-9a-f]{64}$/iD', $event->id) !== 1
            || !is_int($event->created_at ?? null)
            || ($event->kind === 30040
                ? EventWorkspaceScopePolicy::isScopedInventoryList($tags)
                : EventWorkspaceScopePolicy::isScoped($tags))) {
            return null;
        }

        $entity = new Event();
        $entity->setTags(array_values(array_filter($tags, static fn ($tag): bool =>
            is_array($tag) && is_string($tag[0] ?? null)
            && (!in_array($tag[0], ['t', 'L'], true) || !isset($tag[1]) || is_string($tag[1]))
        )));

        return $entity->isNSFW() ? null : $coordinate;
    }

    /** @param array<array-key, mixed> $tags */
    private function tag(array $tags, string $name): ?string
    {
        foreach ($tags as $tag) {
            if (is_array($tag) && ($tag[0] ?? null) === $name && is_string($tag[1] ?? null)) {
                return $tag[1];
            }
        }
        return null;
    }
}
