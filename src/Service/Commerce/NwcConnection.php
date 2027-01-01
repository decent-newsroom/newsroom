<?php

declare(strict_types=1);

namespace App\Service\Commerce;

/** Parsed NWC connection. Never log or serialize this object. */
final readonly class NwcConnection
{
    private function __construct(public string $walletPubkey, public string $secret, public string $relay) {}

    public static function fromUri(string $uri): self
    {
        $parts = parse_url($uri);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'nostr+walletconnect' || !preg_match('/^[a-f0-9]{64}$/D', $parts['host'] ?? '') || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment']) || !in_array($parts['path'] ?? '', ['', '/'], true)) {
            throw new NwcException('Invalid NWC connection.');
        }
        $query = [];
        foreach (explode('&', $parts['query'] ?? '') as $param) {
            [$key, $value] = array_pad(explode('=', $param, 2), 2, '');
            $query[urldecode($key)][] = urldecode($value);
        }
        if (count($query['secret'] ?? []) !== 1 || count($query['relay'] ?? []) !== 1 || !preg_match('/^[a-f0-9]{64}$/D', $query['secret'][0])) {
            throw new NwcException('NWC requires one relay and one valid connection secret.');
        }
        return new self($parts['host'], $query['secret'][0], $query['relay'][0]);
    }
}
