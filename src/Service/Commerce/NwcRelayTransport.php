<?php

declare(strict_types=1);

namespace App\Service\Commerce;

use Amp\TimeoutCancellation;
use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\Connection\UnlimitedConnectionPool;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Socket\DnsSocketConnector;
use Amp\Websocket\Client\Rfc6455Connector;
use Amp\Websocket\Client\WebsocketConnection;
use Amp\Websocket\Client\WebsocketHandshake;

/** A dedicated socket prevents the generic relay pool from missing ephemeral replies. */
class NwcRelayTransport
{
    public function __construct() {}

    /** @return list<array<string, mixed>> */
    public function info(string $relay, string $walletPubkey): array
    {
        $socket = $this->open($relay);
        $cancel = new TimeoutCancellation(15);
        $subscription = bin2hex(random_bytes(12));
        $events = [];
        try {
            $socket->sendText(json_encode(['REQ', $subscription, ['kinds' => [13194], 'authors' => [$walletPubkey], 'limit' => 10]], JSON_THROW_ON_ERROR));
            while (($frame = $this->next($socket, $cancel)) !== null) {
                if (($frame[0] ?? null) === 'EOSE' && ($frame[1] ?? null) === $subscription) {
                    return $events;
                }
                if (($frame[0] ?? null) === 'EVENT' && ($frame[1] ?? null) === $subscription && is_array($frame[2] ?? null)) {
                    $events[] = $frame[2];
                    if (count($events) >= 10) {
                        return $events;
                    }
                }
            }
            throw new NwcException('Wallet relay closed before its info response.');
        } catch (\Throwable $e) {
            throw new NwcException('Unable to read wallet relay info.', 0, $e);
        } finally {
            $socket->close();
        }
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    public function exchange(string $relay, string $walletPubkey, string $clientPubkey, array $event): array
    {
        try {
            $socket = $this->open($relay);
        } catch (\Throwable $e) {
            throw new NwcRequestNotSentException('Wallet relay connection failed before request.', 0, $e);
        }
        $cancel = new TimeoutCancellation(15);
        $subscription = bin2hex(random_bytes(12));
        $publishAttempted = false;
        try {
            // Relay processes these frames in order; subscribe before publishing an ephemeral request.
            $socket->sendText(json_encode(['REQ', $subscription, ['kinds' => [23195], 'authors' => [$walletPubkey], '#p' => [$clientPubkey], '#e' => [$event['id']]]], JSON_THROW_ON_ERROR));
            $publishAttempted = true;
            $socket->sendText(json_encode(['EVENT', $event], JSON_THROW_ON_ERROR));
            while (($frame = $this->next($socket, $cancel)) !== null) {
                if (($frame[0] ?? null) === 'OK' && ($frame[1] ?? null) === $event['id'] && ($frame[2] ?? null) === false) {
                    throw new NwcException('Wallet relay rejected request.');
                }
                if (($frame[0] ?? null) === 'EVENT' && ($frame[1] ?? null) === $subscription && is_array($frame[2] ?? null)) {
                    return $frame[2];
                }
            }
            throw new NwcException('Wallet relay closed before its response.');
        } catch (\Throwable $e) {
            if (!$publishAttempted) {
                throw new NwcRequestNotSentException('Wallet request was not sent.', 0, $e);
            }
            throw new NwcException('Wallet request failed or timed out.', 0, $e);
        } finally {
            $socket->close();
        }
    }

    private function open(string $relay): WebsocketConnection
    {
        $parts = parse_url($relay);
        $host = strtolower($parts['host'] ?? '');
        if ($parts === false || ($parts['scheme'] ?? '') !== 'wss' || $host === ''
            || filter_var($host, FILTER_VALIDATE_IP) !== false || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || !str_contains($host, '.') || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new NwcException('Wallet relay must use a valid WSS hostname.');
        }
        try {
            $socketConnector = new DnsSocketConnector(new PublicNwcDnsResolver());
            $httpClient = (new HttpClientBuilder())
                ->usingPool(new UnlimitedConnectionPool(new DefaultConnectionFactory($socketConnector)))
                ->followRedirects(0)
                ->retry(0)
                ->build();
            return (new Rfc6455Connector(httpClient: $httpClient))->connect(new WebsocketHandshake($relay), new TimeoutCancellation(10));
        } catch (\Throwable $e) {
            throw new NwcException('Unable to connect to wallet relay.', 0, $e);
        }
    }

    /** @return array<mixed>|null */
    private function next(WebsocketConnection $socket, TimeoutCancellation $cancel): ?array
    {
        while (($message = $socket->receive($cancel)) !== null) {
            if (!$message->isText()) {
                continue;
            }
            $frame = json_decode($message->buffer($cancel, 131072), true);
            if (is_array($frame)) {
                return $frame;
            }
        }
        return null;
    }
}
