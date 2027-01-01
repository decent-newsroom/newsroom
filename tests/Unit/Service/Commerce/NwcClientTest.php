<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Commerce;

use App\Service\Commerce\NwcClient;
use App\Service\Commerce\NwcConnection;
use App\Service\Commerce\NwcCredentialCipher;
use App\Service\Commerce\NwcException;
use App\Service\Commerce\NwcRequestNotSentException;
use App\Service\Commerce\NwcRelayTransport;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrSigner;
use Innis\Nostr\Core\Domain\ValueObject\Identity\ConversationKey;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PrivateKey;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use Innis\Nostr\Core\Domain\ValueObject\SecretKeyMaterial;
use Innis\Nostr\Core\Infrastructure\Adapter\Nip04EncryptionAdapter;
use Innis\Nostr\Core\Infrastructure\Adapter\Nip44EncryptionAdapter;
use Innis\Nostr\Core\Infrastructure\Adapter\Secp256k1EcdhAdapter;
use Innis\Nostr\Core\Infrastructure\Adapter\Secp256k1SignatureAdapter;
use PHPUnit\Framework\TestCase;

final class NwcClientTest extends TestCase
{
    public function testCipherAuthenticatesAndRequiresKey(): void
    {
        $cipher = new NwcCredentialCipher(base64_encode(random_bytes(32)));
        $encrypted = $cipher->encrypt('secret connection');
        self::assertStringNotContainsString('secret connection', $encrypted);
        self::assertSame('secret connection', $cipher->decrypt($encrypted));
        $this->expectException(NwcException::class);
        (new NwcCredentialCipher())->decrypt($encrypted);
    }

    public function testCreatesAndLooksUpInvoicesWithVerifiedEncryptedResponses(): void
    {
        [$client, $uri] = $this->client();
        $client->checkCapabilities($uri);
        $invoice = $client->makeInvoice($uri, 123, 'Admission');
        self::assertSame(123000, $invoice['amount_msats']);
        self::assertSame('lnbc-example', $invoice['invoice']);
        $lookup = $client->lookupInvoice($uri, $invoice['payment_hash']);
        self::assertSame('settled', $lookup['state']);
        self::assertSame(123000, $lookup['amount_msats']);
    }

    public function testRejectsWrongResponseCorrelation(): void
    {
        [$client, $uri, $relay] = $this->client();
        $relay->wrongRequestId = true;
        $this->expectException(NwcException::class);
        $client->makeInvoice($uri, 123, 'Admission');
    }

    public function testSupportsLegacyNip04Wallets(): void
    {
        [$client, $uri, $relay] = $this->client();
        $relay->legacyEncryption = true;
        self::assertSame(123000, $client->makeInvoice($uri, 123, 'Admission')['amount_msats']);
    }

    public function testRejectsUnverifiedCapabilityEvent(): void
    {
        [$client, $uri, $relay] = $this->client();
        $relay->tamperInfo = true;
        $this->expectException(NwcException::class);
        $client->checkCapabilities($uri);
    }

    public function testCapabilityFailureProvesNoInvoiceRequestWasSent(): void
    {
        [$client, $uri, $relay] = $this->client();
        $relay->tamperInfo = true;
        try {
            $client->makeInvoice($uri, 123, 'Admission');
            self::fail('Invalid capability event should fail.');
        } catch (NwcRequestNotSentException) {
            self::assertSame(0, $relay->exchangeCalls);
        }
    }

    public function testAnExchangeTimeoutRemainsAmbiguous(): void
    {
        [$client, $uri, $relay] = $this->client();
        $relay->failExchange = true;
        try {
            $client->makeInvoice($uri, 123, 'Admission');
            self::fail('A failed exchange should fail.');
        } catch (NwcException $e) {
            self::assertNotInstanceOf(NwcRequestNotSentException::class, $e);
            self::assertSame(1, $relay->exchangeCalls);
        }
    }

    public function testRejectsAmbiguousConnectionSecrets(): void
    {
        $this->expectException(NwcException::class);
        NwcConnection::fromUri('nostr+walletconnect://' . str_repeat('a', 64) . '?relay=wss%3A%2F%2Fwallet.example&secret=' . str_repeat('b', 64) . '&secret=' . str_repeat('c', 64));
    }

    public function testLocalhostRelayIsDenied(): void
    {
        $this->expectException(NwcException::class);
        (new NwcRelayTransport())->info('wss://localhost', str_repeat('a', 64));
    }

    public function testCipherRejectsAlteredCiphertext(): void
    {
        $cipher = new NwcCredentialCipher(base64_encode(random_bytes(32)));
        $encrypted = $cipher->encrypt('secret connection');
        $data = base64_decode(substr($encrypted, 3), true);
        $data[30] = chr(ord($data[30]) ^ 1);
        $this->expectException(NwcException::class);
        $cipher->decrypt('v1:' . base64_encode($data));
    }

    /** @return array{NwcClient, string, FakeNwcRelay} */
    private function client(): array
    {
        $signer = new NostrSigner(Secp256k1SignatureAdapter::create());
        $relay = new FakeNwcRelay($signer);
        $walletPubkey = $signer->signWithPrivateKey(13194, [], '', $relay->walletSecret)->getPubkey()->toHex();
        $uri = 'nostr+walletconnect://' . $walletPubkey . '?relay=wss%3A%2F%2Fwallet.example&secret=' . str_repeat('0', 63) . '2';
        return [new NwcClient($relay, $signer, new NostrEventVerifier($signer)), $uri, $relay];
    }
}

final class FakeNwcRelay extends NwcRelayTransport
{
    public string $walletSecret;
    public bool $wrongRequestId = false;
    public bool $tamperInfo = false;
    public bool $legacyEncryption = false;
    public bool $failExchange = false;
    public int $exchangeCalls = 0;

    public function __construct(private NostrSigner $signer)
    {
        parent::__construct();
        $this->walletSecret = str_repeat('0', 63) . '1';
    }

    public function info(string $relay, string $walletPubkey): array
    {
        $info = $this->signer->signWithPrivateKey(13194, $this->legacyEncryption ? [] : [['encryption', 'nip44_v2']], 'make_invoice lookup_invoice', $this->walletSecret)->toArray();
        if ($this->tamperInfo) {
            $info['content'] .= ' pay_invoice';
        }
        return [$info];
    }

    public function exchange(string $relay, string $walletPubkey, string $clientPubkey, array $event): array
    {
        ++$this->exchangeCalls;
        if ($this->failExchange) {
            throw new NwcException('Simulated ambiguous timeout.');
        }
        $secret = PrivateKey::fromHex($this->walletSecret);
        $public = PublicKey::fromHex($clientPubkey);
        $ecdh = Secp256k1EcdhAdapter::create();
        $key = $this->legacyEncryption ? new SecretKeyMaterial($ecdh->computeSharedX($secret, $public)) : ConversationKey::derive($secret, $public, $ecdh);
        try {
            $cipher = $this->legacyEncryption ? new Nip04EncryptionAdapter() : new Nip44EncryptionAdapter();
            $request = json_decode($cipher->decrypt($event['content'], $key), true, 32, JSON_THROW_ON_ERROR);
            $result = ['type' => 'incoming', 'payment_hash' => str_repeat('a', 64), 'amount' => 123000, 'expires_at' => time() + 900];
            if ($request['method'] === 'make_invoice') {
                $result['invoice'] = 'lnbc-example';
            } else {
                $result['state'] = 'settled';
                $result['settled_at'] = time();
            }
            $encrypted = $cipher->encrypt(json_encode(['result_type' => $request['method'], 'result' => $result, 'error' => null], JSON_THROW_ON_ERROR), $key);
            return $this->signer->signWithPrivateKey(23195, [['p', $clientPubkey], ['e', $this->wrongRequestId ? str_repeat('b', 64) : $event['id']]], $encrypted, $this->walletSecret)->toArray();
        } finally {
            $key->zero();
            $secret->zero();
        }
    }
}
