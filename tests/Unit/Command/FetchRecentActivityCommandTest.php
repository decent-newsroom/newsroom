<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\FetchRecentActivityCommand;
use App\Entity\Event;
use App\Repository\EventRepository;
use App\Service\GenericEventProjector;
use App\Service\Nostr\NostrRequestExecutor;
use App\Service\Nostr\RelayEndpoint;
use App\Service\Nostr\RelayQueryRequest;
use App\Service\Nostr\RelayQueryResult;
use App\Service\Nostr\RelaySet;
use App\Service\Nostr\RelaySetFactory;
use DecentNewsroom\NostrKernelBundle\Exception\InvalidNostrEvent;
use Innis\Nostr\Core\Domain\Entity\Event as RelayEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class FetchRecentActivityCommandTest extends TestCase
{
    public function testRefreshOnlyProjectsNewRecentPublicActivityOnceAcrossRelays(): void
    {
        $now = time();
        $author = str_repeat('a', 64);
        $root = [['A', '30023:' . $author . ':article'], ['K', '30023']];
        $source = [['e', str_repeat('b', 64)]];
        $event = static fn (int $id, int $kind, array $tags, int $age = 60, string $sig = 'c') => RelayEvent::fromArray([
            'id' => sprintf('%064x', $id), 'kind' => $kind, 'pubkey' => $author, 'tags' => $tags,
            'created_at' => $now - $age, 'content' => 'excerpt', 'sig' => str_repeat($sig, 128),
        ]);
        $comment = $event(1, 1111, $root);
        $highlight = $event(2, 9802, $source);
        $known = $event(3, 9802, $source);
        $relays = new RelaySet([new RelayEndpoint('wss://one.example.org'), new RelayEndpoint('wss://two.example.org')]);
        $factory = $this->createMock(RelaySetFactory::class);
        $factory->expects(self::once())->method('getDefault')->willReturn($relays);
        $executor = $this->createMock(NostrRequestExecutor::class);
        $executor->expects(self::once())->method('execute')->with(self::callback(
            static function (RelayQueryRequest $request) use ($relays, $now): bool {
                self::assertSame($relays, $request->getRelaySet());
                [$comments, $highlights] = $request->getFilters();
                self::assertSame([1111], $comments['kinds']);
                self::assertSame(['30023'], $comments['#K']);
                self::assertSame([9802], $highlights['kinds']);
                foreach ([$comments, $highlights] as $filter) {
                    self::assertGreaterThanOrEqual($now, $filter['until']);
                    self::assertSame(86400, $filter['until'] - $filter['since']);
                    self::assertSame(50, $filter['limit']);
                }
                return true;
            },
        ))->willReturn([
            new RelayQueryResult('wss://one.example.org', [
                $event(1, 1111, $root, sig: 'd'), $highlight, $known,
                $event(4, 1111, $root, 86401), $event(5, 9802, $source, -3600),
                $event(6, 1111, [['E', str_repeat('e', 64)], ...$root]),
                $event(7, 1111, [...$root, ['h', 'private']]),
                $event(8, 9802, [...$source, ['content-warning', 'sensitive']]),
                $event(9, 9802, [...$source, ['a', '34550:' . $author . ':community']]),
                $event(10, 9802, [['r', 'https://example.org']]), $event(11, 1, $root),
            ], true),
            new RelayQueryResult('wss://two.example.org', [$comment, $highlight], true),
        ]);
        $ids = [sprintf('%064x', 1), sprintf('%064x', 2), sprintf('%064x', 3)];
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::exactly(2))->method('findExistingIds')
            ->willReturnOnConsecutiveCalls([$ids[2] => true], [$ids[0] => true, $ids[1] => true]);
        $projector = $this->createMock(GenericEventProjector::class);
        $projected = [];
        $projector->expects(self::exactly(3))->method('projectEventFromNostrEvent')
            ->willReturnCallback(static function (object $raw, string $relay) use (&$projected): Event {
                if ($raw->sig === str_repeat('d', 128)) {
                    throw new InvalidNostrEvent('Invalid signature');
                }
                $projected[$raw->id] = $relay;
                return new Event();
            });
        $test = new CommandTester(new FetchRecentActivityCommand($factory, $executor, $events, $projector, new NullLogger()));
        self::assertSame(Command::SUCCESS, $test->execute([]));
        self::assertSame([$ids[0] => 'wss://two.example.org', $ids[1] => 'wss://one.example.org'], $projected);
        self::assertStringContainsString('Unique candidates: 3. Already stored: 1. Newly available: 2.', $test->getDisplay());
    }

    public function testNoCompletedRelayDoesNotReportAnEmptySuccess(): void
    {
        $factory = $this->createMock(RelaySetFactory::class);
        $factory->method('getDefault')->willReturn(new RelaySet([new RelayEndpoint('wss://one.example.org')]));
        $executor = $this->createMock(NostrRequestExecutor::class);
        $executor->method('execute')->willReturn([new RelayQueryResult('wss://one.example.org', error: 'timeout')]);
        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects(self::never())->method('projectEventFromNostrEvent');
        $test = new CommandTester(new FetchRecentActivityCommand(
            $factory, $executor, $this->createMock(EventRepository::class), $projector, new NullLogger(),
        ));

        self::assertSame(Command::FAILURE, $test->execute([]));
    }
}
