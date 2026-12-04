<?php

declare(strict_types=1);

namespace App\Bookshelf;

use App\Api\Books\Dto\Nip01Filter;
use App\Api\Books\Dto\PublicationSearchRequest;
use App\Api\Books\Elasticsearch\BooksIndex;
use App\Api\Books\Elasticsearch\EventQueryBuilder;
use App\Api\Books\Elasticsearch\PublicationQueryBuilder;
use App\Api\Books\Http\ApiException;
use App\Api\Books\Presenter\NostrEventPresenter;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Exception\MercuryRequestException;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Exception\MercuryUnavailableException;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Model\MercuryEvent;

/** Reads the site's Books index through the configured Elasticsearch client. */
class BookshelfIndex
{
    public function __construct(
        private readonly BooksIndex $index,
        private readonly EventQueryBuilder $eventQueries,
        private readonly PublicationQueryBuilder $publicationQueries,
        private readonly NostrEventPresenter $presenter,
    ) {}

    /** @return list<MercuryEvent> */
    public function searchPublications(string $query): array
    {
        return $this->search('publications.search', fn (): array => $this->publicationQueries->search(
            PublicationSearchRequest::fromArray(['q' => $query, 'limit' => 60]),
        ));
    }

    public function getEvent(string $id): ?MercuryEvent
    {
        return $this->getPublicationEventsByIds([$id])[0] ?? null;
    }

    /** @param list<string> $ids @return list<MercuryEvent> */
    public function getPublicationEventsByIds(array $ids): array
    {
        return $this->byIds(30040, $ids);
    }

    /** @param list<string> $ids @return list<MercuryEvent> */
    public function getEventsByIds(array $ids): array
    {
        return $this->byIds(30041, $ids);
    }

    /** @param list<string> $authors @param list<string> $identifiers @return list<MercuryEvent> */
    public function getPublicationsByAuthors(array $authors, int $limit, array $identifiers): array
    {
        return $this->byAddresses(30040, $authors, $limit, $identifiers);
    }

    /** @param list<string> $authors @param list<string> $identifiers @return list<MercuryEvent> */
    public function getChaptersByAuthors(array $authors, int $limit, array $identifiers): array
    {
        return $this->byAddresses(30041, $authors, $limit, $identifiers);
    }

    /**
     * @param list<array{pubkey: string, identifier: string}> $coordinates
     * @return list<MercuryEvent>
     */
    public function getChapterRevisions(array $coordinates): array
    {
        return $this->byCoordinate(30041, 'chapters.by_coordinate', $coordinates);
    }

    /**
     * @param list<array{pubkey: string, identifier: string}> $coordinates
     * @return list<MercuryEvent>
     */
    public function getPublicationRevisions(array $coordinates): array
    {
        return $this->byCoordinate(30040, 'publications.by_coordinate', $coordinates);
    }

    /**
     * @param list<array{pubkey: string, identifier: string}> $coordinates
     * @return list<MercuryEvent>
     */
    private function byCoordinate(int $kind, string $operation, array $coordinates): array
    {
        return $this->search(
            $operation,
            fn (): array => $this->eventQueries->revisionsByCoordinate($kind, $coordinates),
            latestInBuckets: 'coordinates',
        );
    }

    /** @return list<MercuryEvent> */
    public function findParentIndexes(string $chapterCoordinate): array
    {
        return $this->filter(['kinds' => [30040], '#a' => [$chapterCoordinate], 'limit' => 10]);
    }

    /** @param list<string> $ids @return list<MercuryEvent> */
    private function byIds(int $kind, array $ids): array
    {
        $events = [];
        foreach (array_chunk(array_values(array_unique($ids)), 100) as $batch) {
            array_push($events, ...$this->filter(['kinds' => [$kind], 'ids' => $batch, 'limit' => count($batch)]));
        }

        return $events;
    }

    /** @param list<string> $authors @param list<string> $identifiers @return list<MercuryEvent> */
    private function byAddresses(int $kind, array $authors, int $limit, array $identifiers): array
    {
        if ($authors === [] || $identifiers === []) {
            return [];
        }

        return $this->filter([
            'kinds' => [$kind],
            'authors' => $authors,
            '#d' => $identifiers,
            'limit' => min(100, $limit),
        ]);
    }

    /** @param array<string, mixed> $filter @return list<MercuryEvent> */
    private function filter(array $filter): array
    {
        return $this->search('events.filter', fn (): array => $this->eventQueries->filter(Nip01Filter::fromArray($filter)));
    }

    /** @param callable(): array<string, mixed> $buildQuery @return list<MercuryEvent> */
    private function search(string $operation, callable $buildQuery, ?string $latestInBuckets = null): array
    {
        try {
            $hits = $this->index->search($operation, $buildQuery(), $latestInBuckets);
        } catch (ApiException $exception) {
            if ($exception->status() < 500) {
                throw new MercuryRequestException('Invalid Books index query.', previous: $exception);
            }
            throw new MercuryUnavailableException('The local Books index is unavailable.', previous: $exception);
        }

        $events = [];
        foreach ($hits as $hit) {
            $payload = $this->presenter->present($hit['source'], $hit['id']);
            if ($payload === null) {
                continue;
            }
            try {
                $events[] = MercuryEvent::fromArray($payload);
            } catch (\InvalidArgumentException) {
                // Skip malformed event identities while retaining other hits.
            }
        }

        return $events;
    }
}
