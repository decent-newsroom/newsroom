<?php

declare(strict_types=1);

namespace App\Bookshelf;

use App\Repository\EventRepository;
use App\Service\Magazine\MagazineStructureService;
use App\Service\Magazine\PublicationIndexClassifier;

final readonly class BookshelfMagazineLinks
{
    public function __construct(
        private EventRepository $events,
        private MagazineStructureService $magazines,
        private PublicationIndexClassifier $classifier,
    ) {}

    /** @param list<array{title: string, eventId: string}> $parents
     *  @return list<array{title: string, slug: string}>
     */
    public function find(string $coordinate, array $parents): array
    {
        $candidates = [$coordinate];
        foreach ($this->events->findByIds(array_column($parents, 'eventId')) as $event) {
            foreach ($event->getTags() as $tag) {
                if (($tag[0] ?? null) === 'd' && is_string($tag[1] ?? null)) {
                    $candidates[] = '30040:' . $event->getPubkey() . ':' . $tag[1];
                    break;
                }
            }
        }

        $links = [];
        foreach (array_unique($candidates) as $candidate) {
            $parts = explode(':', $candidate, 3);
            if (count($parts) !== 3 || $parts[2] === '') {
                continue;
            }
            $event = $this->magazines->findLatestIndexBySlug($parts[2]);
            if ($event === null || strtolower($event->getPubkey()) !== strtolower($parts[1])
                || $this->classifier->isBook($event->getTags())) {
                continue;
            }
            $links[] = ['title' => $event->getTitle() ?: $parts[2], 'slug' => $parts[2]];
        }

        return $links;
    }
}
