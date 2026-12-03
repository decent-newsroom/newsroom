<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Cache;

use App\ReadModel\RedisView\RedisViewFactory;
use App\Service\Cache\RedisViewStore;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class RedisViewStoreProfileReadTest extends TestCase
{
    public function testCorruptProfileCacheIsReportedWithoutDeletingItOnRead(): void
    {
        $redis = $this->createMock(\Redis::class);
        $redis->expects(self::once())->method('get')->willReturn('invalid compressed data');
        $redis->expects(self::never())->method('del');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            'Invalid compressed profile tab data',
            self::arrayHasKey('key'),
        );
        $store = new RedisViewStore($redis, $this->createMock(RedisViewFactory::class), $logger);

        self::assertSame(
            ['data' => null, 'isStale' => true, 'isCached' => false],
            $store->fetchProfileTabData(str_repeat('a', 64), 'overview'),
        );
    }
}
