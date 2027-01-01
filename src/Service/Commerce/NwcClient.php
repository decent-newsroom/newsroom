<?php

declare(strict_types=1);

namespace App\Service\Commerce;

use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrSigner;
use Innis\Nostr\Core\Domain\Entity\Event;
use Innis\Nostr\Core\Domain\ValueObject\Identity\ConversationKey;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PrivateKey;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use Innis\Nostr\Core\Domain\ValueObject\SecretKeyMaterial;
use Innis\Nostr\Core\Infrastructure\Adapter\Nip04EncryptionAdapter;
use Innis\Nostr\Core\Infrastructure\Adapter\Nip44EncryptionAdapter;
use Innis\Nostr\Core\Infrastructure\Adapter\Secp256k1EcdhAdapter;

/** NIP-47 client restricted in code to invoice creation and lookup. */
final readonly class NwcClient
{
    public function __construct(private NwcRelayTransport $relay, private NostrSigner $signer, private NostrEventVerifier $verifier) {}

    public function checkCapabilities(string $uri): void
    {
        $connection = NwcConnection::fromUri($uri);
        try {
            // Validate that the secret is an actual secp256k1 private key before
            // marking a connection usable. This local event is never published.
            $this->signer->signWithPrivateKey(23194, [], '', $connection->secret);
        } catch (\Throwable $e) {
            throw new NwcException('Invalid wallet connection key.', 0, $e);
        }
        $this->encryptionMode($connection);
    }

    /** @return array{invoice: string, payment_hash: string, amount_msats: int, expires_at: int} */
    public function makeInvoice(string $uri, int $sats, string $description, int $expirySeconds = 900): array
    {
        if ($sats <= 0 || $sats > intdiv(PHP_INT_MAX, 1000) || $expirySeconds < 1 || $expirySeconds > 86400) {
            throw new NwcException('Invalid invoice amount or expiration.');
        }
        $result = $this->request($uri, 'make_invoice', ['amount' => $sats * 1000, 'description' => $description, 'expiry' => $expirySeconds]);
        if (!is_string($result['invoice'] ?? null) || $result['invoice'] === '' || !self::validHash($result['payment_hash'] ?? null)
            || ($result['amount'] ?? null) !== $sats * 1000 || ($result['type'] ?? null) !== 'incoming'
            || !is_int($result['expires_at'] ?? null) || $result['expires_at'] <= time()) {
            throw new NwcException('Wallet returned invalid invoice details.');
        }
        return ['invoice' => $result['invoice'], 'payment_hash' => $result['payment_hash'], 'amount_msats' => $result['amount'], 'expires_at' => $result['expires_at']];
    }

    /** @return array{payment_hash: string, amount_msats: int, state: string, settled_at: ?int, expires_at: ?int} */
    public function lookupInvoice(string $uri, string $paymentHash): array
    {
        if (!self::validHash($paymentHash)) {
            throw new NwcException('Invalid payment hash.');
        }
        $result = $this->request($uri, 'lookup_invoice', ['payment_hash' => $paymentHash]);
        if (($result['payment_hash'] ?? null) !== $paymentHash || ($result['type'] ?? null) !== 'incoming' || !is_int($result['amount'] ?? null) || $result['amount'] <= 0) {
            throw new NwcException('Wallet returned invalid invoice details.');
        }
        $settledAt = $result['settled_at'] ?? null;
        $expiresAt = $result['expires_at'] ?? null;
        $state = $result['state'] ?? ($settledAt !== null ? 'settled' : 'pending');
        if (!is_string($state) || !in_array($state, ['pending', 'settled', 'accepted', 'expired', 'failed'], true)
            || ($settledAt !== null && (!is_int($settledAt) || $settledAt <= 0))
            || ($expiresAt !== null && (!is_int($expiresAt) || $expiresAt <= 0))
            || ($state === 'settled' && $settledAt === null)) {
            throw new NwcException('Wallet returned invalid settlement state.');
        }
        return ['payment_hash' => $paymentHash, 'amount_msats' => $result['amount'], 'state' => $state, 'settled_at' => $settledAt, 'expires_at' => $expiresAt];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function request(string $uri, string $method, array $params): array
    {
        try {
            $connection = NwcConnection::fromUri($uri);
            $mode = $this->encryptionMode($connection);
        } catch (\Throwable $e) {
            throw new NwcRequestNotSentException('Wallet request could not be prepared.', 0, $e);
        }
        $private = PrivateKey::fromHex($connection->secret);
        $public = PublicKey::fromHex($connection->walletPubkey);
        if ($private === null || $public === null) {
            throw new NwcRequestNotSentException('Invalid wallet connection keys.');
        }
        $exchangeStarted = false;
        try {
            $content = $this->crypt(json_encode(['method' => $method, 'params' => $params], JSON_THROW_ON_ERROR), $private, $public, $mode, true);
            $request = $this->signer->signWithPrivateKey(23194, [['p', $connection->walletPubkey], ['encryption', $mode], ['expiration', (string) (time() + 60)]], $content, $connection->secret);
            $exchangeStarted = true;
            $raw = $this->relay->exchange($connection->relay, $connection->walletPubkey, $request->getPubkey()->toHex(), $request->toArray());
            $response = $this->verifiedEvent($raw, 23195, $connection->walletPubkey);
            $tags = $response->getTags()->toArray();
            if (!self::hasTag($tags, 'p', $request->getPubkey()->toHex()) || !self::hasTag($tags, 'e', $request->getId()->toHex())) {
                throw new NwcException('Wallet response does not match the request.');
            }
            $data = json_decode($this->crypt((string) $response->getContent(), $private, $public, $mode, false), true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($data) || ($data['result_type'] ?? null) !== $method || ($data['error'] ?? null) !== null || !is_array($data['result'] ?? null)) {
                throw new NwcException('Wallet rejected or returned an invalid response.');
            }
            return $data['result'];
        } catch (NwcException $e) {
            throw $e;
        } catch (\Throwable $e) {
            if (!$exchangeStarted) {
                throw new NwcRequestNotSentException('Wallet request could not be prepared.', 0, $e);
            }
            throw new NwcException('Wallet request could not be verified.', 0, $e);
        } finally {
            $private->zero();
        }
    }

    private function encryptionMode(NwcConnection $connection): string
    {
        $latest = null;
        foreach ($this->relay->info($connection->relay, $connection->walletPubkey) as $raw) {
            try {
                $event = $this->verifiedEvent($raw, 13194, $connection->walletPubkey);
                if ($latest === null || $event->getCreatedAt()->toInt() > $latest->getCreatedAt()->toInt()) {
                    $latest = $event;
                }
            } catch (\Throwable) {
                continue;
            }
        }
        if ($latest === null) {
            throw new NwcException('No verified wallet capability event.');
        }
        $methods = preg_split('/\s+/', trim((string) $latest->getContent()));
        if (!in_array('make_invoice', $methods, true) || !in_array('lookup_invoice', $methods, true)) {
            throw new NwcException('Wallet must support make_invoice and lookup_invoice.');
        }
        $modes = ['nip04'];
        foreach ($latest->getTags()->toArray() as $tag) {
            if (($tag[0] ?? null) === 'encryption' && is_string($tag[1] ?? null)) {
                $modes = preg_split('/\s+/', trim($tag[1]));
                break;
            }
        }
        if (in_array('nip44_v2', $modes, true)) {
            return 'nip44_v2';
        }
        if (in_array('nip04', $modes, true)) {
            return 'nip04';
        }
        throw new NwcException('Wallet encryption is unsupported.');
    }

    /** @param array<string, mixed> $raw */
    private function verifiedEvent(array $raw, int $kind, string $pubkey): Event
    {
        $event = $this->verifier->fromArray($raw);
        if ($event->getKind()->toInt() !== $kind || $event->getPubkey()->toHex() !== $pubkey || !$this->verifier->verify($event)) {
            throw new NwcException('Invalid wallet event.');
        }
        return $event;
    }

    private function crypt(string $value, PrivateKey $private, PublicKey $public, string $mode, bool $encrypt): string
    {
        $ecdh = Secp256k1EcdhAdapter::create();
        if ($mode === 'nip44_v2') {
            $key = ConversationKey::derive($private, $public, $ecdh);
            try {
                $cipher = new Nip44EncryptionAdapter();
                return $encrypt ? $cipher->encrypt($value, $key) : $cipher->decrypt($value, $key);
            } finally {
                $key->zero();
            }
        }
        $shared = new SecretKeyMaterial($ecdh->computeSharedX($private, $public));
        try {
            $cipher = new Nip04EncryptionAdapter();
            return $encrypt ? $cipher->encrypt($value, $shared) : $cipher->decrypt($value, $shared);
        } finally {
            $shared->zero();
        }
    }

    private static function validHash(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    /** @param list<list<string>> $tags */
    private static function hasTag(array $tags, string $name, string $value): bool
    {
        foreach ($tags as $tag) {
            if (($tag[0] ?? null) === $name && ($tag[1] ?? null) === $value) {
                return true;
            }
        }
        return false;
    }
}
