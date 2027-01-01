<?php

declare(strict_types=1);

namespace App\Service\Commerce;

use Amp\Cancellation;
use Amp\Dns\DnsException;
use Amp\Dns\DnsRecord;
use Amp\Dns\DnsResolver;

use function Amp\Dns\dnsResolver;

/** Supplies only public addresses to the socket connector that performs the connection. */
final readonly class PublicNwcDnsResolver implements DnsResolver
{
    public function __construct(private ?DnsResolver $resolver = null) {}

    public function resolve(string $name, ?int $typeRestriction = null, ?Cancellation $cancellation = null): array
    {
        $records = ($this->resolver ?? dnsResolver())->resolve($name, $typeRestriction, $cancellation);
        // Fail closed even if an injected resolver violates its non-empty contract.
        if ($records === []) { // @phpstan-ignore identical.alwaysFalse
            throw new DnsException('Wallet relay has no addresses.');
        }
        foreach ($records as $record) {
            if (!in_array($record->getType(), [DnsRecord::A, DnsRecord::AAAA], true) || !self::isPublicAddress($record->getValue())) {
                throw new DnsException('Wallet relay resolved to a non-public address.');
            }
        }
        // DnsSocketConnector connects directly to these returned IPs; it does not
        // perform another hostname lookup after this validation.
        return $records;
    }

    public function query(string $name, int $type, ?Cancellation $cancellation = null): array
    {
        throw new DnsException('Direct DNS queries are not used by the wallet connector.');
    }

    public static function isPublicAddress(string $address): bool
    {
        $bytes = @inet_pton($address);
        if ($bytes === false || filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        if (strlen($bytes) === 4) {
            // PHP's filter flags do not cover every special-use IPv4 block.
            foreach (['0.0.0.0/8', '100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4'] as $range) {
                if (self::inRange($bytes, $range)) {
                    return false;
                }
            }
            return true;
        }

        // Accept global unicast only; exclude translation and transition ranges
        // that could embed or route to non-public IPv4 addresses.
        if (!self::inRange($bytes, '2000::/3')) {
            return false;
        }
        foreach (['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'] as $range) {
            if (self::inRange($bytes, $range)) {
                return false;
            }
        }
        return true;
    }

    private static function inRange(string $address, string $range): bool
    {
        [$network, $prefix] = explode('/', $range, 2);
        $base = inet_pton($network);
        if ($base === false || strlen($base) !== strlen($address)) {
            return false;
        }
        $bits = (int) $prefix;
        $whole = intdiv($bits, 8);
        $remainder = $bits % 8;
        if (substr($address, 0, $whole) !== substr($base, 0, $whole)) {
            return false;
        }
        return $remainder === 0 || ((ord($address[$whole]) ^ ord($base[$whole])) & (0xff << (8 - $remainder))) === 0;
    }
}
