<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Bookshelf\BookshelfIndex;
use App\Entity\Event;
use App\Enum\KindsEnum;
use App\Repository\EventRepository;
use App\Service\ChapterParentPublicationResolver;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Exception\MercuryUnavailableException;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Model\MercuryEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ChapterParentPublicationResolverTest extends TestCase
{
    public function testReturnsLocalPublicationWithoutCallingBooksIndex(): void
    {
        $coordinate = $this->chapterCoordinate();
        $parent = $this->makeEvent([
            ['d', 'weekly'],
            ['title', 'Weekly publication'],
            ['a', $coordinate],
        ]);

        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())
            ->method('findReferencingEvents')
            ->with('a', $coordinate, [KindsEnum::PUBLICATION_INDEX->value], 1)
            ->willReturn([$parent]);

        $index = $this->createMock(BookshelfIndex::class);
        $index->expects(self::never())->method('findParentIndexes');

        $result = $this->resolver($repository, $index)->resolve($coordinate);

        self::assertSame([
            'title' => 'Weekly publication',
            'eventId' => str_repeat('b', 64),
        ], $result);
    }

    public function testFallsBackToBooksIndexAndAcceptsOnlyAnExactChapterReference(): void
    {
        $coordinate = $this->chapterCoordinate();
        $response = $this->response([
            [
                'kind' => KindsEnum::PUBLICATION_INDEX->value,
                'id' => str_repeat('b', 64),
                'tags' => [['d', 'wrong'], ['a', '30041:' . str_repeat('c', 64) . ':other']],
            ],
            [
                'kind' => KindsEnum::PUBLICATION_INDEX->value,
                'id' => str_repeat('d', 64),
                'tags' => [['d', 'weekly'], ['title', 'Indexed publication'], ['a', $coordinate]],
            ],
        ]);

        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())->method('findReferencingEvents')->willReturn([]);
        $index = $this->createMock(BookshelfIndex::class);
        $index->expects(self::once())
            ->method('findParentIndexes')
            ->with($coordinate)
            ->willReturn($response);

        $result = $this->resolver($repository, $index)->resolve($coordinate);

        self::assertSame([
            'title' => 'Indexed publication',
            'eventId' => str_repeat('d', 64),
        ], $result);
    }

    public function testReturnsNullWhenBooksIndexFails(): void
    {
        $coordinate = $this->chapterCoordinate();
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())->method('findReferencingEvents')->willReturn([]);
        $index = $this->createMock(BookshelfIndex::class);
        $index->expects(self::once())->method('findParentIndexes')->willThrowException(new MercuryUnavailableException('offline'));

        self::assertNull($this->resolver($repository, $index)->resolve($coordinate));
    }

    public function testReturnsNullWhenBooksIndexHasNoMatchingEvents(): void
    {
        $coordinate = $this->chapterCoordinate();
        $response = $this->response([
            [
                'kind' => KindsEnum::PUBLICATION_INDEX->value,
                'id' => str_repeat('e', 64),
                'tags' => [['d', 'weekly'], ['a', '30041:' . str_repeat('f', 64) . ':other']],
            ],
        ]);

        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())->method('findReferencingEvents')->willReturn([]);
        $index = $this->createMock(BookshelfIndex::class);
        $index->expects(self::once())->method('findParentIndexes')->willReturn($response);

        self::assertNull($this->resolver($repository, $index)->resolve($coordinate));
    }

    private function resolver(EventRepository $repository, BookshelfIndex $index): ChapterParentPublicationResolver
    {
        return new ChapterParentPublicationResolver($repository, $index, new NullLogger());
    }

    /** @param list<array<string, mixed>> $events @return list<MercuryEvent> */
    private function response(array $events): array
    {
        return array_map(static fn (array $event): MercuryEvent => MercuryEvent::fromArray($event + [
            'pubkey' => str_repeat('c', 64), 'created_at' => 100,
        ]), $events);
    }

    private function chapterCoordinate(): string
    {
        return KindsEnum::PUBLICATION_CONTENT->value . ':' . str_repeat('a', 64) . ':intro';
    }

    /** @param list<array{0: string, 1: string}> $tags */
    private function makeEvent(array $tags): Event
    {
        $event = new Event();
        $event->setId(str_repeat('b', 64));
        $event->setKind(KindsEnum::PUBLICATION_INDEX->value);
        $event->setPubkey(str_repeat('c', 64));
        $event->setTags($tags);
        $event->setDTag('weekly');

        return $event;
    }
}
