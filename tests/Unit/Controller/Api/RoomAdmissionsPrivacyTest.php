<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller\Api;

use App\Controller\Api\RoomAdmissionsController;
use App\Entity\PaidRoom;
use App\Entity\RoomAdmission;
use App\Repository\RoomAdmissionRepository;
use App\Security\Nip98RequestAuthenticator;
use App\Security\Nip98RequestVerifier;
use App\Service\Commerce\AdmissionCheckout;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrSigner;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Innis\Nostr\Core\Infrastructure\Adapter\Secp256k1SignatureAdapter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

final class RoomAdmissionsPrivacyTest extends TestCase
{
    private const BUYER_KEY = '0000000000000000000000000000000000000000000000000000000000000002';
    private const OTHER_KEY = '0000000000000000000000000000000000000000000000000000000000000003';

    public function testOnlyPaidBuyerReceivesGroupReference(): void
    {
        [$controller, $admission, $signer] = $this->fixture();
        $pending = $controller->show($this->signedRequest($signer, self::BUYER_KEY), 42);
        self::assertSame(200, $pending->getStatusCode());
        self::assertArrayNotHasKey('group_reference', json_decode($pending->getContent(), true));
        self::assertStringContainsString('no-store', $pending->headers->get('Cache-Control'));

        $admission->markSettled(new \DateTimeImmutable());
        $paid = $controller->show($this->signedRequest($signer, self::BUYER_KEY), 42);
        $data = json_decode($paid->getContent(), true);
        self::assertSame('cordn1private', $data['group_reference']);
        self::assertSame('settled', $data['payment_status']);
        self::assertSame('awaiting', $data['fulfilment_status']);
        self::assertNull($data['invoice']);
        self::assertArrayNotHasKey('encrypted_wallet_snapshot', $data);

        $other = $controller->show($this->signedRequest($signer, self::OTHER_KEY), 42);
        self::assertSame(404, $other->getStatusCode());
        self::assertStringNotContainsString('cordn1private', $other->getContent());
    }

    public function testMissingAuthorizationCannotReadAdmission(): void
    {
        [$controller] = $this->fixture();
        $response = $controller->show(Request::create('https://example.com/api/admissions/42'), 42);
        self::assertSame(401, $response->getStatusCode());
        self::assertStringNotContainsString('cordn1private', $response->getContent());
    }

    private function fixture(): array
    {
        $signer = new NostrSigner(Secp256k1SignatureAdapter::create());
        $buyer = $signer->signWithPrivateKey(1, [], '', self::BUYER_KEY)->getPubkey()->toHex();
        $owner = str_repeat('a', 64);
        $room = new PaidRoom($owner, '30402:' . $owner . ':salon', 'cordn1private', 5000, 'Terms');
        $admission = new RoomAdmission($room, $buyer, 5000, 'encrypted credential');
        $admission->attachInvoice('lnbc-invoice', str_repeat('b', 64), new \DateTimeImmutable('+15 minutes'));

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getClassMetadata')->willReturn(new ClassMetadata(RoomAdmission::class));
        $em->method('find')->willReturn($admission);
        $query = $this->createMock(Query::class);
        $query->method('getResult')->willReturn([]);
        $builder = $this->createMock(QueryBuilder::class);
        foreach (['select', 'from', 'andWhere', 'setParameter', 'orderBy'] as $method) {
            $builder->method($method)->willReturnSelf();
        }
        $builder->method('getQuery')->willReturn($query);
        $em->method('createQueryBuilder')->willReturn($builder);
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($em);
        $repository = new RoomAdmissionRepository($registry);
        $redis = $this->createMock(\Redis::class);
        $redis->method('set')->willReturn(true);
        $auth = new Nip98RequestAuthenticator(new Nip98RequestVerifier(new NostrEventVerifier($signer)), $redis);
        $checkout = (new \ReflectionClass(AdmissionCheckout::class))->newInstanceWithoutConstructor();

        return [new RoomAdmissionsController($auth, $repository, $checkout, new NullLogger()), $admission, $signer];
    }

    private function signedRequest(NostrSigner $signer, string $key): Request
    {
        $url = 'https://example.com/api/admissions/42';
        $event = $signer->signWithPrivateKey(27235, [['u', $url], ['method', 'GET']], '', $key);
        $request = Request::create($url);
        $request->headers->set('Authorization', 'Nostr ' . base64_encode($event->toJson()));
        return $request;
    }
}
