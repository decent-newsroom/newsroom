<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller\Api;

use App\Controller\Api\CordnRoomReferenceController;
use App\Entity\PaidRoom;
use App\Repository\PaidRoomRepository;
use App\Repository\RoomAdmissionRepository;
use App\Security\Nip98RequestAuthenticator;
use App\Security\Nip98RequestVerifier;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrSigner;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Innis\Nostr\Core\Infrastructure\Adapter\Secp256k1SignatureAdapter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class CordnRoomReferenceControllerTest extends TestCase
{
    /** @dataProvider accessCases */
    public function testReferenceRequiresFreeRoomOrPaidAdmission(int $price, bool $paid, bool $active, int $status, bool $authenticated = true): void
    {
        $signer = new NostrSigner(Secp256k1SignatureAdapter::create());
        $owner = str_repeat('a', 64);
        $room = new PaidRoom($owner, '30402:' . $owner . ':club', 'cordn1example', $price, '');
        $room->setActive($active);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getClassMetadata')->willReturnCallback(static fn (string $class) => new ClassMetadata($class));
        $em->method('find')->willReturnCallback(static fn (string $class, mixed $id) => $class === PaidRoom::class && $id === 42 ? $room : null);
        $query = $this->createMock(Query::class);
        $query->method('getSingleScalarResult')->willReturn($paid ? 1 : 0);
        $builder = $this->createMock(QueryBuilder::class);
        foreach (['select', 'from', 'andWhere', 'setParameter'] as $method) {
            $builder->method($method)->willReturnSelf();
        }
        $builder->method('getQuery')->willReturn($query);
        $em->method('createQueryBuilder')->willReturn($builder);
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($em);
        $redis = $this->createMock(\Redis::class);
        $redis->method('set')->willReturn(true);
        $auth = new Nip98RequestAuthenticator(new Nip98RequestVerifier(new NostrEventVerifier($signer)), $redis);
        $controller = new CordnRoomReferenceController($auth, new PaidRoomRepository($registry), new RoomAdmissionRepository($registry));
        $url = 'https://example.com/api/rooms/42/cordn';
        $event = $signer->signWithPrivateKey(27235, [['u', $url], ['method', 'GET']], '', str_repeat('0', 63) . '2');
        $request = Request::create($url);
        if ($authenticated) {
            $request->headers->set('Authorization', 'Nostr ' . base64_encode($event->toJson()));
        }
        $response = $controller($request, 42);
        self::assertSame($status, $response->getStatusCode());
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $data = json_decode($response->getContent(), true, 32, JSON_THROW_ON_ERROR);
        if ($status === 200) {
            self::assertSame('cordn1example', $data['group_reference']);
            self::assertSame($price === 0 ? 'free' : 'paid', $data['access']);
        } else {
            self::assertArrayNotHasKey('group_reference', $data);
        }
    }

    public static function accessCases(): array
    {
        return [[0, false, true, 200], [100, false, true, 404], [100, true, true, 200], [0, false, false, 404], [100, true, false, 200], [0, false, true, 401, false]];
    }
}
