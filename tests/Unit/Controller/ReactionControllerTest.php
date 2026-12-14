<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Api\ReactionController;
use App\Entity\Event;
use App\Enum\KindsEnum;
use App\Message\PublishReactionMessage;
use App\Repository\EventRepository;
use App\Repository\HighlightRepository;
use App\Service\GenericEventProjector;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrSigner;
use App\Service\Nostr\UserRelayListService;
use App\Service\Reader\HighlightPage;
use App\Service\Reader\ExactInteractionTarget;
use App\Tests\Unit\Support\HighlightSourceVisibilityFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

final class ReactionControllerTest extends TestCase
{
    use HighlightSourceVisibilityFactory;

    private const AUTHOR = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const HIGHLIGHT = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const SOURCE = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    public function testCurrentCountsPlusAndEmptyContentLikes(): void
    {
        $coordinate = '30023:' . str_repeat('a', 64) . ':article';
        $result = $this->createMock(Result::class);
        $result->method('fetchOne')->willReturn('3');

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('executeQuery')
            ->with(
                self::callback(static fn(string $sql): bool => str_contains($sql, 'e.content IN (:likeContent, :emptyLikeContent)')),
                self::callback(static fn(array $params): bool => $params['kind'] === KindsEnum::REACTION->value
                    && $params['likeContent'] === '+'
                    && $params['emptyLikeContent'] === ''
                    && isset($params['aTag'], $params['upperATag']))
            )
            ->willReturn($result);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        $container = new Container();
        $container->set('security.token_storage', new TokenStorage());

        $controller = new ReactionController(
            $this->createMock(LoggerInterface::class),
            new NostrEventVerifier($this->createMock(NostrSigner::class)),
        );
        $controller->setContainer($container);

        $response = $controller->current(new Request(['coordinate' => $coordinate]), $entityManager);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(3, $payload['count']);
        self::assertFalse($payload['liked']);
    }

    /** @dataProvider exactInteractions */
    public function testPublishesTheSignedReferenceAndCountsItsTarget(int $kind, string $content, int $targetKind, bool $omitKind = false): void
    {
        $signer = $this->createMock(NostrSigner::class);
        $signer->expects(self::once())->method('verify')->willReturn(true);
        $verifier = new NostrEventVerifier($signer);
        $controller = new ReactionController($this->createMock(LoggerInterface::class), $verifier);
        $raw = [
            'id' => str_repeat('d', 64), 'pubkey' => str_repeat('e', 64), 'created_at' => 1300,
            'kind' => $kind, 'content' => $content, 'sig' => str_repeat('f', 128),
            'tags' => [['e', self::HIGHLIGHT, 'wss://relay.example.test'], ['p', self::AUTHOR], ['k', (string) $targetKind]],
        ];
        if ($targetKind === 34235) {
            $raw['tags'][] = ['a', '34235:' . self::AUTHOR . ':film', 'wss://relay.example.test'];
        }
        if ($targetKind === 30023) {
            if ($omitKind) {
                array_pop($raw['tags']);
            }
            $raw['tags'][] = ['a', '30023:' . self::AUTHOR . ':article', 'wss://relay.example.test'];
        }
        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects(self::once())->method('projectEventFromNostrEvent')->with((object) $raw, 'local');
        $relays = $this->createMock(UserRelayListService::class);
        $relays->method('getRelaysForPublishing')->willReturn(['wss://relay.example.test']);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (PublishReactionMessage $message) use ($raw): Envelope {
            self::assertEquals($raw, $message->getSignedEvent());

            return new Envelope($message);
        });
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn(['total' => '1', 'active' => null]);
        $result->method('fetchOne')->willReturn(1);
        $conn = $this->createMock(Connection::class);
        $conn->expects(self::once())->method('executeQuery')->with(
            self::stringContains($targetKind === 30023 ? ':aTag' : 'ORDER BY position DESC LIMIT 1'),
            self::callback(static fn (array $params): bool => $targetKind === 30023
                ? json_decode($params['aTag'], true) === [['a', '30023:' . self::AUTHOR . ':article']]
                : $params['eventId'] === self::HIGHLIGHT && $params['kind'] === $kind),
        )->willReturn($result);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($conn);

        $response = $controller->publish(
            new Request(content: json_encode(['event' => $raw], JSON_THROW_ON_ERROR)),
            $relays, $projector, $bus, $em, $this->targets($verifier, $targetKind),
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(1, json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['count']);
    }

    public static function exactInteractions(): iterable
    {
        yield 'highlight like' => [7, '+', 9802];
        yield 'highlight repost' => [16, '', 9802];
        yield 'picture like' => [7, '+', 20];
        yield 'short video repost' => [16, '', 22];
        yield 'addressable video like' => [7, '+', 34235];
        yield 'addressable video repost' => [16, '', 34235];
        yield 'article exact revision and address' => [7, '+', 30023];
        yield 'article exact revision and address without optional k' => [7, '+', 30023, true];
    }

    public function testCurrentHidesProtectedAndWarnedTargetsBeforeCounting(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('getConnection');
        $verifier = $this->makeHighlightVerifier();
        $controller = new ReactionController(new \Psr\Log\NullLogger(), $verifier);
        foreach ([[['content-warning']], [['-']], [['h', 'private']]] as $tags) {
            $response = $controller->current(new Request(['eventId' => self::HIGHLIGHT]), $em,
                $this->targets($verifier, 20, $tags));
            self::assertSame(404, $response->getStatusCode());
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        }
    }

    public function testMismatchedSignedVideoCoordinateIsRejectedBeforePublication(): void
    {
        $verifier = $this->makeHighlightVerifier();
        $controller = new ReactionController(new \Psr\Log\NullLogger(), $verifier);
        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects(self::never())->method('projectEventFromNostrEvent');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $raw = [
            'id' => str_repeat('d', 64), 'pubkey' => self::AUTHOR, 'created_at' => 1300,
            'kind' => 16, 'content' => '', 'sig' => str_repeat('f', 128),
            'tags' => [['e', self::HIGHLIGHT], ['p', self::AUTHOR], ['k', '34235'], ['a', '34235:' . self::AUTHOR . ':wrong']],
        ];
        $response = $controller->publish(new Request(content: json_encode(['event' => $raw], JSON_THROW_ON_ERROR)),
            $this->createMock(UserRelayListService::class), $projector, $bus, $this->createMock(EntityManagerInterface::class),
            $this->targets($verifier, 34235));
        self::assertSame(400, $response->getStatusCode());
    }

    /** @dataProvider mediaKindsPairedWithArticleAddress */
    public function testCannotUseArticleCoordinateToPublishAgainstMedia(string $declaredKind, bool $lookup): void
    {
        $verifier = $this->makeHighlightVerifier();
        $controller = new ReactionController(new \Psr\Log\NullLogger(), $verifier);
        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects(self::never())->method('projectEventFromNostrEvent');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $tags = [['e', self::HIGHLIGHT], ['p', self::AUTHOR], ['a', '30023:' . self::AUTHOR . ':article']];
        if ($declaredKind !== '') {
            $tags[] = ['k', $declaredKind];
        }
        $raw = ['id' => str_repeat('d', 64), 'pubkey' => self::AUTHOR, 'created_at' => 1300,
            'kind' => 7, 'content' => '+', 'sig' => str_repeat('f', 128), 'tags' => $tags];
        $response = $controller->publish(new Request(content: json_encode(['event' => $raw], JSON_THROW_ON_ERROR)),
            $this->createMock(UserRelayListService::class), $projector, $bus, $this->createMock(EntityManagerInterface::class),
            $lookup ? $this->targets($verifier, 34235) : null);
        self::assertSame(400, $response->getStatusCode());
    }

    public static function mediaKindsPairedWithArticleAddress(): iterable
    {
        yield 'declared video' => ['34235', false];
        yield 'misdeclared article with stored video revision' => ['30023', true];
        yield 'missing kind with stored video revision' => ['', true];
    }

    private function targets(NostrEventVerifier $verifier, int $targetKind, ?array $tags = null): ExactInteractionTarget
    {
        $highlight = new Event();
        $highlight->setId(self::HIGHLIGHT);
        $highlight->setKind($targetKind);
        $highlight->setPubkey(self::AUTHOR);
        $highlight->setTags($tags ?? match ($targetKind) {
            9802 => [['e', self::SOURCE]],
            30023 => [['d', 'article']],
            default => [['d', 'film']],
        });
        $source = new Event();
        $source->setId(self::SOURCE);
        $source->setKind(1);
        $source->setPubkey(self::AUTHOR);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findById')->with(self::HIGHLIGHT)->willReturn($highlight);
        $events->expects($targetKind === 9802 ? self::once() : self::never())->method('findHighlightSourceTargets')->with([], [self::SOURCE])
            ->willReturn(['eventIds' => [self::SOURCE => $source], 'coordinates' => []]);
        $security = $this->createMock(Security::class);
        $access = $this->makeHighlightPreviewAccess($security);

        $page = new HighlightPage($this->createMock(HighlightRepository::class), $verifier, $access,
            $this->makeHighlightVisibility($events, security: $security, access: $access));
        return new ExactInteractionTarget($events, $page, $access);
    }
}
