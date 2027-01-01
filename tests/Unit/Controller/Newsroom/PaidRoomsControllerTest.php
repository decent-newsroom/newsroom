<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller\Newsroom;

use App\Controller\Newsroom\PaidRoomsController;
use App\Entity\PaidRoom;
use App\Service\Commerce\PaidRoomListingBuilder;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrKeyService;
use App\Service\Nostr\NostrSigner;
use App\Service\Nostr\UserRelayListService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Innis\Nostr\Core\Infrastructure\Adapter\Secp256k1SignatureAdapter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PaidRoomsControllerTest extends TestCase
{
    private const PRIVATE_KEY = '0000000000000000000000000000000000000000000000000000000000000001';

    public function testOwnerCanPublishCorrectlySignedListing(): void
    {
        [$controller, $room, $builder, $signer, $relays, $client] = $this->fixture();
        $draft = $builder->build('salon', 'Salon', 'Public description', 5000, 'https://example.com/api/admissions?room=42');
        $event = $signer->signWithPrivateKey(30402, $draft['tags'], $draft['content'], self::PRIVATE_KEY);
        $relays->expects(self::once())->method('getRelaysForPublishing')->with($room->getOwnerPubkey())->willReturn(['wss://relay.example']);
        $client->expects(self::once())->method('publishEvent')->willReturn(['wss://relay.example' => true]);

        $response = $controller->publish(42, $this->publishRequest($event->toArray()), $builder, new NostrEventVerifier($signer), $relays, $client);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['success' => true, 'error' => null], json_decode($response->getContent(), true));
        self::assertNotNull($room->getPublishedAt());
    }

    public function testOwnerCanPublishFreeListingWithPublicReference(): void
    {
        [$controller, $room, $builder, $signer, $relays, $client] = $this->fixture();
        $room->setPriceSats(0);
        $draft = $builder->build('salon', 'Salon', 'Public description', 0, 'https://example.com/api/rooms/42/cordn', $room->getGroupReference());
        $event = $signer->signWithPrivateKey(30402, $draft['tags'], $draft['content'], self::PRIVATE_KEY);
        $relays->expects(self::once())->method('getRelaysForPublishing')->willReturn(['wss://relay.example']);
        $client->expects(self::once())->method('publishEvent')->willReturn(['wss://relay.example' => true]);
        $response = $controller->publish(42, $this->publishRequest($event->toArray()), $builder, new NostrEventVerifier($signer), $relays, $client);
        self::assertSame(200, $response->getStatusCode());
    }

    public function testFreeRoomCanBeCreatedWithoutAMerchantWallet(): void
    {
        $signer = new NostrSigner(Secp256k1SignatureAdapter::create());
        $owner = $signer->signWithPrivateKey(1, [], '', self::PRIVATE_KEY)->getPubkey()->toHex();
        $rooms = $this->createMock(EntityRepository::class);
        $wallets = $this->createMock(EntityRepository::class);
        $rooms->method('findOneBy')->willReturn(null);
        $wallets->method('findOneBy')->willReturn(null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(static fn (string $class) => $class === PaidRoom::class ? $rooms : $wallets);
        $em->expects(self::once())->method('persist')->with(self::callback(static function ($room) use ($owner): bool {
            return $room instanceof PaidRoom
                && $room->getPriceSats() === 0
                && $room->getListingCoordinate() === '30402:' . $owner . ':free-reading-room';
        }));
        $em->expects(self::once())->method('flush');
        $controller = new PaidRoomsController($em, new NostrKeyService(), $this->createMock(TranslatorInterface::class));
        $storage = new TokenStorage();
        $storage->setToken(new UsernamePasswordToken(new InMemoryUser($owner, null), 'main'));
        $csrf = $this->createMock(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturn(true);
        $router = $this->createMock(RouterInterface::class);
        $router->method('generate')->willReturn('/paid-rooms/42/listing');
        $container = new Container();
        $container->set('security.token_storage', $storage);
        $container->set('security.csrf.token_manager', $csrf);
        $container->set('router', $router);
        $controller->setContainer($container);
        $request = Request::create('/paid-rooms/new', 'POST', ['_token' => 'ok', 'title' => 'Free Reading Room', 'group_reference' => 'cordn1example', 'price_sats' => '0', 'terms' => '']);
        self::assertSame(302, $controller->create($request)->getStatusCode());
    }

    /** @dataProvider invalidListingCases */
    public function testRejectsAlteredOrPrivateListingBeforeRelayPublication(string $case): void
    {
        [$controller, $room, $builder, $signer, $relays, $client] = $this->fixture();
        $description = $case === 'private_reference' ? 'Join cordn1secretreference' : 'Public description';
        $draft = $builder->build('salon', 'Salon', $description, 5000, 'https://example.com/api/admissions?room=42');
        if ($case === 'price') {
            $draft['tags'][2][1] = '0.00000001';
        }
        $event = $signer->signWithPrivateKey(30402, $draft['tags'], $draft['content'], self::PRIVATE_KEY)->toArray();
        if ($case === 'signature') {
            $event['content'] = 'Changed after signing';
        }
        $client->expects(self::never())->method('publishEvent');
        $response = $controller->publish(42, $this->publishRequest($event), $builder, new NostrEventVerifier($signer), $relays, $client);
        self::assertSame(400, $response->getStatusCode());
    }

    public static function invalidListingCases(): array
    {
        return [['price'], ['signature'], ['private_reference']];
    }

    public function testOtherUserCannotPublishTheOwnersRoom(): void
    {
        [$controller, , $builder, $signer, $relays, $client] = $this->fixture(otherUser: true);
        $client->expects(self::never())->method('publishEvent');
        $this->expectException(NotFoundHttpException::class);
        $controller->publish(42, $this->publishRequest([]), $builder, new NostrEventVerifier($signer), $relays, $client);
    }

    public function testInvalidCsrfCannotPublish(): void
    {
        [$controller, , $builder, $signer, $relays, $client] = $this->fixture(validCsrf: false);
        $client->expects(self::never())->method('publishEvent');
        $this->expectException(AccessDeniedException::class);
        $controller->publish(42, $this->publishRequest([]), $builder, new NostrEventVerifier($signer), $relays, $client);
    }

    public function testInactiveRoomCannotPublish(): void
    {
        [$controller, $room, $builder, $signer, $relays, $client] = $this->fixture();
        $room->setActive(false);
        $client->expects(self::never())->method('publishEvent');
        $this->expectException(NotFoundHttpException::class);
        $controller->publish(42, $this->publishRequest([]), $builder, new NostrEventVerifier($signer), $relays, $client);
    }

    private function fixture(bool $otherUser = false, bool $validCsrf = true): array
    {
        $signer = new NostrSigner(Secp256k1SignatureAdapter::create());
        $owner = $signer->signWithPrivateKey(1, [], '', self::PRIVATE_KEY)->getPubkey()->toHex();
        $room = new PaidRoom($owner, '30402:' . $owner . ':salon', 'https://staircase.chat/app/#cordn1secretreference', 5000, 'Terms');
        $user = $otherUser ? str_repeat('a', 64) : $owner;
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturnCallback(static fn (array $criteria): ?PaidRoom => $criteria === ['id' => 42, 'ownerPubkey' => $owner] ? $room : null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->with(PaidRoom::class)->willReturn($repository);
        $controller = new PaidRoomsController($em, new NostrKeyService(), $this->createMock(TranslatorInterface::class));
        $storage = new TokenStorage();
        $storage->setToken(new UsernamePasswordToken(new InMemoryUser($user, null), 'main'));
        $csrf = $this->createMock(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturnCallback(static fn (CsrfToken $token): bool => $validCsrf && $token->getId() === 'paid_rooms_publish_42' && $token->getValue() === 'valid-token');
        $container = new Container();
        $container->set('security.token_storage', $storage);
        $container->set('security.csrf.token_manager', $csrf);
        $controller->setContainer($container);

        return [$controller, $room, new PaidRoomListingBuilder(), $signer, $this->createMock(UserRelayListService::class), $this->createMock(NostrClient::class)];
    }

    private function publishRequest(array $event): Request
    {
        $request = Request::create('https://example.com/paid-rooms/42/publish', 'POST', content: json_encode(['event' => $event], JSON_THROW_ON_ERROR));
        $request->headers->set('X-CSRF-Token', 'valid-token');
        return $request;
    }
}
