<?php

declare(strict_types=1);

namespace App\Bookshelf;

use App\Repository\EventRepository;
use App\Repository\HiddenCoordinateRepository;
use App\Service\EventWorkspace\EventWorkspaceScopePolicy;
use App\Service\Reader\ContentAuthorAccessPolicy;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Exception\MercuryApiException;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Model\MercuryEvent;
use Psr\Log\LoggerInterface;

/**
 * @phpstan-type BookReference array{type: 'a'|'e', coordinate: ?string, relay: ?string, eventId: ?string, pubkey: ?string}
 */
final readonly class BookshelfDirectoryBooks
{
    // The API's combined author/d filter can match one coordinate per pair.
    public const PAGE_SIZE = 10;
    private const KIND = 30040;

    public function __construct(
        private BookshelfIndex $booksIndex,
        private EventRepository $events,
        private BookshelfBookPresentation $bookPresentation,
        private LoggerInterface $logger,
        private ContentAuthorAccessPolicy $authors,
        private HiddenCoordinateRepository $hidden,
    ) {}

    /**
     * @param list<BookReference> $references
     * @return array{books: list<array<string, mixed>>, missing: int, available: bool, missingReferences: list<BookReference>}
     */
    public function resolve(array $references): array
    {
        if (count($references) > self::PAGE_SIZE) {
            throw new \InvalidArgumentException('Resolve one Bookshelf directory page at a time.');
        }

        $resolved = [];
        $failed = false;
        if ($references !== []) {
            $exact = array_filter($references, static fn (array $reference): bool => $reference['eventId'] !== null);
            $current = array_diff_key($references, $exact);
            $identifiersByAuthor = $this->identifiersByAuthor($current);
            $identifiers = array_values(array_unique(array_filter(
                array_merge(...array_values($identifiersByAuthor)),
                static fn (string $identifier): bool => trim($identifier) !== '',
            )));

            try {
                if ($exact !== []) {
                    $ids = array_values(array_unique(array_column($exact, 'eventId')));
                    $resolved += $this->match($exact, $this->booksIndex->getPublicationEventsByIds($ids));
                }
                if ($identifiers !== []) {
                    $authors = array_keys($identifiersByAuthor);
                    $resolved += $this->match($current, $this->booksIndex->getPublicationsByAuthors(
                        $authors, count($authors) * count($identifiers), $identifiers,
                    ));
                }
            } catch (MercuryApiException $exception) {
                $failed = true;
                $this->logger->warning('My Books publication lookup failed.', [
                    'source' => 'Elasticsearch', 'error' => $exception->getMessage(),
                ]);
            }
        }

        $remaining = array_diff_key($references, $resolved);
        if ($remaining !== []) {
            $local = $this->queryDatabase($remaining);
            $resolved += $this->match($remaining, $local['events']);
            $failed = $failed || $local['failed'];
        }

        $books = [];
        $matched = 0;
        $suppressed = array_fill_keys($this->authors->suppressedPubkeys(array_values(array_unique(array_map(
            static fn (MercuryEvent $event): string => $event->pubkey,
            $resolved,
        )))), true);
        $coordinates = [];
        foreach ($resolved as $event) {
            $coordinate = $this->coordinate($event);
            if ($coordinate !== null) {
                $coordinates[] = $coordinate;
            }
        }
        $hidden = array_fill_keys($this->hidden->findHiddenCoordinates(array_values(array_unique($coordinates))), true);
        $missingReferences = [];
        foreach ($references as $position => $reference) {
            $event = $resolved[$position] ?? null;
            if ($event === null || EventWorkspaceScopePolicy::isScopedInventoryList($event->tags)
                || isset($suppressed[$event->pubkey])
                || isset($hidden[$this->coordinate($event) ?? ''])) {
                $missingReferences[] = $reference;
                continue;
            }
            $card = $this->bookPresentation->cardFromEvent((object) $event->toArray(), $reference['relay']);
            if ($card !== null) {
                $books[$card['coordinate']] ??= $card;
                ++$matched;
            } else {
                $missingReferences[] = $reference;
            }
        }

        return [
            'books' => array_values($books),
            'missing' => count($references) - $matched,
            'available' => !$failed || $books !== [],
            'missingReferences' => $missingReferences,
        ];
    }

    /** @param array<int, BookReference> $references @return array<string, list<string>> */
    private function identifiersByAuthor(array $references): array
    {
        $identifiersByAuthor = [];
        foreach ($references as $reference) {
            if ($reference['eventId'] === null && $reference['coordinate'] !== null) {
                [, $author, $identifier] = explode(':', $reference['coordinate'], 3);
                $identifiersByAuthor[$author][] = $identifier;
            }
        }

        return $identifiersByAuthor;
    }

    /**
     * @param array<int, BookReference> $references
     * @return array{events: list<MercuryEvent>, failed: bool}
     */
    private function queryDatabase(array $references): array
    {
        $ids = array_values(array_unique(array_filter(array_column($references, 'eventId'), 'is_string')));
        $coordinates = [];
        foreach ($references as $reference) {
            if ($reference['eventId'] === null && $reference['coordinate'] !== null) {
                $coordinates[] = $reference['coordinate'];
            }
        }

        try {
            $targets = $this->events->findPublicationIndexTargets(array_values(array_unique($coordinates)), $ids);
        } catch (\Throwable $exception) {
            $this->logger->warning('My Books database lookup failed.', ['exception' => $exception]);

            return ['events' => [], 'failed' => true];
        }

        $events = [];
        foreach ([...array_values($targets['eventIds']), ...array_values($targets['coordinates'])] as $event) {
            try {
                $events[] = MercuryEvent::fromArray([
                    'id' => $event->getId(), 'pubkey' => $event->getPubkey(), 'kind' => $event->getKind(),
                    'created_at' => $event->getCreatedAt(), 'content' => $event->getContent(),
                    'sig' => $event->getSig(), 'tags' => $event->getTags(),
                ]);
            } catch (\InvalidArgumentException $exception) {
                $this->logger->warning('My Books received a malformed local event.', ['error' => $exception->getMessage()]);
            }
        }

        return ['events' => $events, 'failed' => false];
    }

    /**
     * @param array<int, BookReference> $references
     * @param list<MercuryEvent> $events
     * @return array<int, MercuryEvent>
     */
    private function match(array $references, array $events): array
    {
        $exact = $latest = $coordinates = [];
        foreach ($events as $event) {
            if ($event->kind !== self::KIND) {
                continue;
            }
            $coordinate = $this->coordinate($event);
            if ($coordinate === null) {
                continue;
            }
            $exact[$event->id] = $event;
            $coordinates[$event->id] = $coordinate;
            $current = $latest[$coordinate] ?? null;
            if ($current === null || $event->createdAt > $current->createdAt
                || ($event->createdAt === $current->createdAt && strcmp($event->id, $current->id) < 0)) {
                $latest[$coordinate] = $event;
            }
        }

        $matched = [];
        foreach ($references as $position => $reference) {
            $id = $reference['eventId'];
            $coordinate = $reference['coordinate'];
            if ($id !== null) {
                if (isset($exact[$id]) && ($coordinate === null || $coordinates[$id] === $coordinate)) {
                    $matched[$position] = $exact[$id];
                }
            } elseif ($coordinate !== null && isset($latest[$coordinate])) {
                $matched[$position] = $latest[$coordinate];
            }
        }

        return $matched;
    }

    private function coordinate(MercuryEvent $event): ?string
    {
        foreach ($event->tags as $tag) {
            if (($tag[0] ?? null) === 'd') {
                return isset($tag[1]) && $tag[1] !== '' ? self::KIND . ':' . $event->pubkey . ':' . $tag[1] : null;
            }
        }

        return null;
    }
}
