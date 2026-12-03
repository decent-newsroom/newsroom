<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use App\Twig\Components\Molecules\CategoryLink;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class CategoryLinkLocalReadTest extends TestCase
{
    public function testSeparateRendersReadCurrentLocalTitleWithoutSharingAnInProcessView(): void
    {
        $first = $this->createMock(Result::class);
        $first->method('fetchAssociative')->willReturn(['tags' => json_encode([['title', 'First']])]);
        $second = $this->createMock(Result::class);
        $second->method('fetchAssociative')->willReturn(['tags' => json_encode([['title', 'Second']])]);
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(2))->method('executeQuery')->willReturnOnConsecutiveCalls($first, $second);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->expects(self::never())->method('persist');
        $em->expects(self::never())->method('flush');
        $coordinate = ['a', '30040:' . str_repeat('a', 64) . ':category'];
        $one = new CategoryLink($em);
        $one->mount($coordinate);
        $two = new CategoryLink($em);
        $two->mount($coordinate);
        self::assertSame('First', $one->title);
        self::assertSame('Second', $two->title);
    }
}
