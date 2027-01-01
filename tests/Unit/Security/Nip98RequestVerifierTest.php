<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Security\Nip98RequestVerifier;
use App\Security\Nip98RequestAuthenticator;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrSigner;
use Innis\Nostr\Core\Infrastructure\Adapter\Secp256k1SignatureAdapter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class Nip98RequestVerifierTest extends TestCase
{
    public function testAcceptsSignedRequestAndRejectsChangedBody(): void
    {
        $signer = new NostrSigner(Secp256k1SignatureAdapter::create());
        $body = '{"room":"abc"}';
        $tags = [['u', 'https://example.com/api/admissions'], ['method', 'POST'], ['payload', hash('sha256', $body)]];
        $event = $signer->signWithPrivateKey(27235, $tags, '', str_repeat('0', 63) . '1');
        $header = 'Nostr ' . base64_encode($event->toJson());
        $verifier = new Nip98RequestVerifier(new NostrEventVerifier($signer));
        $request = Request::create('https://example.com/api/admissions', 'POST', content: $body);
        $request->headers->set('Authorization', $header);
        self::assertSame($event->getPubkey()->toHex(), $verifier->verify($request)['pubkey']);

        $changed = Request::create('https://example.com/api/admissions', 'POST', content: '{"room":"other"}');
        $changed->headers->set('Authorization', $header);
        $this->expectException(\InvalidArgumentException::class);
        $verifier->verify($changed);
    }

    public function testRejectsAlteredSignedEvent(): void
    {
        $signer = new NostrSigner(Secp256k1SignatureAdapter::create());
        $event = $signer->signWithPrivateKey(27235, [['u', 'https://example.com/api/admissions'], ['method', 'GET']], '', str_repeat('0', 63) . '1')->toArray();
        $event['tags'][0][1] = 'https://example.com/api/other';
        $request = Request::create('https://example.com/api/other');
        $request->headers->set('Authorization', 'Nostr ' . base64_encode(json_encode($event, JSON_THROW_ON_ERROR)));
        $this->expectException(\InvalidArgumentException::class);
        (new Nip98RequestVerifier(new NostrEventVerifier($signer)))->verify($request);
    }

    public function testAuthenticatorConsumesAnEventAtomicallyAndRejectsReplay(): void
    {
        $signer = new NostrSigner(Secp256k1SignatureAdapter::create());
        $event = $signer->signWithPrivateKey(27235, [['u', 'https://example.com/api/admissions'], ['method', 'GET']], '', str_repeat('0', 63) . '1');
        $request = Request::create('https://example.com/api/admissions');
        $request->headers->set('Authorization', 'Nostr ' . base64_encode($event->toJson()));
        $redis = $this->createMock(\Redis::class);
        $redis->expects(self::exactly(2))->method('set')
            ->with('nip98:admissions:' . $event->getId()->toHex(), '1', ['nx', 'ex' => 125])
            ->willReturnOnConsecutiveCalls(true, false);
        $authenticator = new Nip98RequestAuthenticator(new Nip98RequestVerifier(new NostrEventVerifier($signer)), $redis);
        self::assertSame($event->getPubkey()->toHex(), $authenticator->authenticate($request));
        $this->expectException(\InvalidArgumentException::class);
        $authenticator->authenticate($request);
    }
}
