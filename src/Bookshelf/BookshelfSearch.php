<?php

declare(strict_types=1);

namespace App\Bookshelf;

use App\Dto\EventWorkspace\EventPresentation;
use App\Repository\HiddenCoordinateRepository;
use App\Service\EventWorkspace\EventWorkspaceScopePolicy;
use App\Service\Reader\ContentAuthorAccessPolicy;

final readonly class BookshelfSearch
{
    public function __construct(
        private BookshelfIndex $index,
        private BookshelfBookPresentation $presentation,
        private ContentAuthorAccessPolicy $authors,
        private HiddenCoordinateRepository $hidden,
    ) {}

    /** @return list<array<string, mixed>> */
    public function search(string $query): array
    {
        $books = [];
        foreach ($this->index->searchPublications($query) as $event) {
            if (EventWorkspaceScopePolicy::isScopedInventoryList($event->tags)
                || EventPresentation::hasSensitiveTagEvidence($event->tags)) {
                continue;
            }
            $book = $this->presentation->cardFromEvent((object) $event->toArray(), null);
            if ($book === null) {
                continue;
            }
            $current = $books[$book['coordinate']] ?? null;
            if ($current === null || $book['createdAt'] > $current['createdAt']
                || ($book['createdAt'] === $current['createdAt'] && strcmp($book['id'], $current['id']) < 0)) {
                $books[$book['coordinate']] = $book;
            }
        }

        $pubkeys = array_values(array_unique(array_column($books, 'pubkey')));
        $suppressed = array_fill_keys($this->authors->suppressedPubkeys($pubkeys), true);
        $hidden = array_fill_keys($this->hidden->findHiddenCoordinates(array_keys($books)), true);

        return array_slice(array_values(array_filter(
            $books,
            static fn (array $book): bool => !isset($suppressed[$book['pubkey']]) && !isset($hidden[$book['coordinate']]),
        )), 0, 40);
    }
}
