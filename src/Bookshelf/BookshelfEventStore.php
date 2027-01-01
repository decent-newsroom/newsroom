<?php

declare(strict_types=1);

namespace App\Bookshelf;

use App\Enum\KindsEnum;
use App\Repository\EventRepository;
use DecentNewsroom\BookshelfBundle\Contract\DirectoryEventStoreInterface;
use DecentNewsroom\BookshelfBundle\Service\Bookshelf\BookshelfDirectoryService;

final class BookshelfEventStore implements DirectoryEventStoreInterface
{
    public function __construct(
        private readonly EventRepository $eventRepository,
    ) {
    }

    public function findAllByPubkeyAndKind(string $pubkeyHex, int $kind, int $limit = 100): array
    {
        // The bundle looks for My Books in just the last 50 directory events.
        // Edits to custom shelves must never push the default shelf out of view.
        if ($kind === KindsEnum::DIRECTORY->value && $limit > 0) {
            $myBooks = $this->eventRepository->findLatestBySignedCoordinate(
                $kind, strtolower($pubkeyHex), BookshelfDirectoryService::IDENTIFIER,
            );

            return $myBooks === null ? [] : [$myBooks];
        }

        return $this->eventRepository->findAllByPubkeyAndKind($pubkeyHex, $kind, $limit);
    }
}
