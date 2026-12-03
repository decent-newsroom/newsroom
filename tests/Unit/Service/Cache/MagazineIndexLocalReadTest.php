<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Cache;

use App\Entity\Event;
use App\Enum\KindsEnum;
use App\Repository\EventRepository;
use App\Repository\UserEntityRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Nostr\NostrClient;
use App\Service\ProfileUpdateDispatcher;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Response;

final class MagazineIndexLocalReadTest extends TestCase
{
    public function testColdLookupReturnsNewestIndexWithoutWriting(): void
    {
        $pool = new ArrayAdapter();
        $old = $this->event('book', 10);
        $new = $this->event('book', 20);
        $service = $this->service($pool, [$old, $this->event('other', 30), $new]);
        self::assertSame($new, $service->getMagazineIndexLocally('book'));
        self::assertFalse($pool->getItem('magazine-index-book')->isHit());
    }

    public function testWarmLookupUsesCachedIndexWithoutDatabase(): void
    {
        $pool = new ArrayAdapter();
        $cached = $this->event('book', 10);
        $item = $pool->getItem('magazine-index-book');
        $item->set($cached);
        $pool->save($item);
        $service = $this->service($pool, [], false);
        self::assertEquals($cached, $service->getMagazineIndexLocally('book'));
    }

    /** @dataProvider invalidCachedValues */
    public function testInvalidLegacyValuesFallBackToDatabaseWithoutReplacingCache(mixed $value): void
    {
        $pool = new ArrayAdapter();
        $item = $pool->getItem('magazine-index-book');
        $item->set($value);
        $pool->save($item);
        $index = $this->event('book', 20);
        self::assertSame($index, $this->service($pool, [$index])->getMagazineIndexLocally('book'));
        self::assertEquals($value, $pool->getItem('magazine-index-book')->get());
    }

    public static function invalidCachedValues(): iterable
    {
        yield 'old missing response' => [new Response('Magazine not found', 404)];
        yield 'cached null' => [null];
        yield 'invalid object' => [(object) ['title' => 'not an event']];
        $other = new Event();
        $other->setId('wrong-index');
        $other->setKind(30040);
        $other->setTags([['d', 'other']]);
        yield 'wrong slug' => [$other];
    }

    public function testMissingLookupReturnsNullWithoutCaching(): void
    {
        $pool = new ArrayAdapter();
        self::assertNull($this->service($pool, [])->getMagazineIndexLocally('missing'));
        self::assertFalse($pool->getItem('magazine-index-missing')->isHit());
    }

    public function testExistingCachePopulatingApiRetainsWriteBehaviorAndReturnsNullOnAbsence(): void
    {
        $pool = new ArrayAdapter();
        $index = $this->event('book', 20);
        $service = $this->service($pool, [$index]);
        self::assertEquals($index, $service->getMagazineIndex('book'));
        self::assertTrue($pool->getItem('magazine-index-book')->isHit());
        self::assertNull($service->getMagazineIndex('missing'));
        self::assertTrue($pool->getItem('magazine-index-missing')->isHit());
        $item = $pool->getItem('magazine-index-legacy');
        $item->set(new Response('Magazine not found', 404));
        $pool->save($item);
        self::assertNull($service->getMagazineIndex('legacy'));
    }

    private function service(ArrayAdapter $pool, array $events, bool $database = true): RedisCacheService
    {
        $repo = $this->createMock(EventRepository::class);
        $repo->expects($database ? self::atLeastOnce() : self::never())
            ->method('findBy')->with(['kind' => KindsEnum::PUBLICATION_INDEX])->willReturn($events);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->with(Event::class)->willReturn($repo);
        $em->expects(self::never())->method('persist');
        $em->expects(self::never())->method('flush');
        return new RedisCacheService($this->createMock(NostrClient::class), $pool, $em, new NullLogger(),
            $this->createMock(ProfileUpdateDispatcher::class), $this->createMock(UserEntityRepository::class));
    }

    private function event(string $slug, int $timestamp): Event
    {
        $event = new Event();
        $event->setId($slug . $timestamp);
        $event->setKind(30040);
        $event->setCreatedAt($timestamp);
        $event->setTags([['d', $slug], ['title', $slug]]);
        return $event;
    }
}
