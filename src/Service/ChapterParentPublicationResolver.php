<?php

declare(strict_types=1);

namespace App\Service;

use App\Bookshelf\BookshelfIndex;
use App\Entity\Event;
use App\Enum\KindsEnum;
use App\Repository\EventRepository;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Exception\MercuryApiException;
use Psr\Log\LoggerInterface;

final class ChapterParentPublicationResolver
{
    public function __construct(
        private readonly EventRepository $eventRepository,
        private readonly BookshelfIndex $booksIndex,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{title: string, eventId: ?string}|null
     */
    public function resolve(string $chapterCoordinate): ?array
    {
        try {
            $localParents = $this->eventRepository->findReferencingEvents(
                'a',
                $chapterCoordinate,
                [KindsEnum::PUBLICATION_INDEX->value],
                1,
            );

            $localParent = $localParents[0] ?? null;
            if ($localParent instanceof Event) {
                return $this->fromEvent($localParent);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Unable to resolve a chapter parent publication locally.', [
                'coordinate' => $chapterCoordinate,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            foreach ($this->booksIndex->findParentIndexes($chapterCoordinate) as $event) {
                if ($event->kind !== KindsEnum::PUBLICATION_INDEX->value
                    || !in_array(['a', $chapterCoordinate], array_map(
                        static fn (array $tag): array => array_slice($tag, 0, 2),
                        $event->tags,
                    ), true)) {
                    continue;
                }

                return [
                    'title' => $event->firstNonEmptyTagValue(['title', 'd']) ?? substr($event->id, 0, 12),
                    'eventId' => $this->eventId($event->id),
                ];
            }
        } catch (MercuryApiException $exception) {
            $this->logger->warning('Unable to resolve a chapter parent publication from Elasticsearch.', [
                'exception' => $exception,
            ]);
        }

        return null;
    }

    /**
     * @return array{title: string, eventId: ?string}
     */
    private function fromEvent(Event $event): array
    {
        $slug = $event->getDTag() ?: $event->getSlug();
        $title = trim((string) ($event->getTitle() ?? ''));
        if ($title === '') {
            $title = $slug ?: substr($event->getId(), 0, 12);
        }

        return [
            'title' => $title,
            'eventId' => $this->eventId($event->getId()),
        ];
    }

    private function eventId(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = strtolower(trim($value));

        return preg_match('/^[a-f0-9]{64}$/', $value) === 1 ? $value : null;
    }
}
