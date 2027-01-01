<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Commerce;

use Amp\Dns\DnsException;
use Amp\Dns\DnsRecord;
use Amp\Dns\DnsResolver;
use App\Service\Commerce\PublicNwcDnsResolver;
use PHPUnit\Framework\TestCase;

final class PublicNwcDnsResolverTest extends TestCase
{
    /** @dataProvider addresses */
    public function testAddressFiltering(string $address, bool $public): void
    {
        self::assertSame($public, PublicNwcDnsResolver::isPublicAddress($address));
    }

    public static function addresses(): array
    {
        return [
            ['8.8.8.8', true], ['1.1.1.1', true], ['2001:4860:4860::8888', true],
            ['127.0.0.1', false], ['10.0.0.1', false], ['172.16.0.1', false], ['192.168.1.1', false],
            ['169.254.169.254', false], ['100.64.0.1', false], ['198.18.0.1', false],
            ['192.0.2.1', false], ['224.0.0.1', false], ['0.0.0.0', false],
            ['::1', false], ['fc00::1', false], ['fe80::1', false], ['::ffff:127.0.0.1', false],
            ['64:ff9b::a00:1', false], ['2002:0a00:0001::1', false], ['2001:db8::1', false],
            ['not-an-address', false],
        ];
    }

    public function testConnectorReceivesTheSameValidatedDnsRecords(): void
    {
        $records = [new DnsRecord('8.8.8.8', DnsRecord::A), new DnsRecord('2001:4860:4860::8888', DnsRecord::AAAA)];
        $resolver = $this->createMock(DnsResolver::class);
        $resolver->expects(self::once())->method('resolve')->with('wallet.example', null, null)->willReturn($records);
        self::assertSame($records, (new PublicNwcDnsResolver($resolver))->resolve('wallet.example'));
    }

    public function testMixedPublicAndPrivateDnsAnswersAreRejected(): void
    {
        $resolver = $this->createMock(DnsResolver::class);
        $resolver->method('resolve')->willReturn([new DnsRecord('8.8.8.8', DnsRecord::A), new DnsRecord('10.0.0.1', DnsRecord::A)]);
        $this->expectException(DnsException::class);
        (new PublicNwcDnsResolver($resolver))->resolve('wallet.example');
    }

    public function testRebindingToPrivateAddressIsRejectedOnNextConnection(): void
    {
        $resolver = $this->createMock(DnsResolver::class);
        $resolver->method('resolve')->willReturnOnConsecutiveCalls(
            [new DnsRecord('8.8.8.8', DnsRecord::A)],
            [new DnsRecord('127.0.0.1', DnsRecord::A)],
        );
        $safe = new PublicNwcDnsResolver($resolver);
        self::assertSame('8.8.8.8', $safe->resolve('wallet.example')[0]->getValue());
        $this->expectException(DnsException::class);
        $safe->resolve('wallet.example');
    }
}
