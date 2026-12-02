<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Api\ChapterFetchController;
use App\Entity\Event;
use App\Repository\DeletedEventRepository;
use App\Repository\EventRepository;
use App\Repository\HiddenCoordinateRepository;
use App\Service\EventWorkspace\EventPreviewAccessPolicy;
use App\Service\Graph\RecordIdentityService;
use App\Service\Nostr\NostrKeyService;
use App\Service\Reader\ArticleAccessService;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\UserMuteListService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserInterface;

final class ChapterFetchControllerTest extends TestCase
{
    /** @dataProvider unsafeRequests */
    public function testUnknownTargetNeverQueuesWithoutAuthorizedSource(array $extra): void
    {
        $controller = $this->controller();
        $response = $controller->fetchChapter($this->request($extra + [
            'coordinate' => '30041:' . str_repeat('a', 64) . ':intro',
        ]));
        self::assertSame(403, $response->getStatusCode());
        self::assertFalse(json_decode($response->getContent(), true)['queued']);
    }

    public static function unsafeRequests(): array
    {
        return [
            'arbitrary coordinate' => [[]],
            'untrusted magazine slug' => [['mag' => 'weekly']],
            'forged source and pin' => [['sourceEventId' => str_repeat('d', 64), 'position' => 3, 'versionEventId' => str_repeat('e', 64)]],
            'arbitrary relay' => [['relayHints' => ['wss://private.example']]],
        ];
    }

    public function testGuestAndInvalidCsrfAreRejected(): void
    {
        $controller = $this->controller();
        $request = $this->request(['coordinate' => '30041:' . str_repeat('a', 64) . ':intro']);
        $controller->user = null;
        self::assertSame(401, $controller->fetchChapter($request)->getStatusCode());
        $controller->user = $this->user();
        $controller->validCsrf = false;
        self::assertSame(403, $controller->fetchChapter($request)->getStatusCode());
    }

    public function testLocalPublicChapterIsReadyAndMismatchedSignedIdentityIsNot(): void
    {
        $event = $this->event([['d', 'intro']]);
        $coordinate = '30041:' . str_repeat('a', 64) . ':intro';
        $controller = $this->controller($event);
        self::assertSame('ready', json_decode($controller->fetchChapter($this->request(['coordinate' => $coordinate]))->getContent(), true)['status']);
        self::assertSame('ready', json_decode($controller->status(new Request(query: ['coordinate' => $coordinate]))->getContent(), true)['status']);
        $controller = $this->controller($this->event([['d', 'other'], ['d', 'intro']]));
        self::assertSame(404, $controller->fetchChapter($this->request(['coordinate' => $coordinate]))->getStatusCode());
    }

    /** @dataProvider scopedTags */
    public function testScopedLocalTargetIsNotExposedOrQueued(array $tags): void
    {
        $controller = $this->controller($this->event($tags));
        $coordinate = '30041:' . str_repeat('a', 64) . ':intro';
        self::assertSame(404, $controller->fetchChapter($this->request(['coordinate' => $coordinate]))->getStatusCode());
        self::assertSame(404, $controller->status(new Request(query: ['coordinate' => $coordinate]))->getStatusCode());
    }

    public static function scopedTags(): array
    {
        return [
            'community marker' => [[['d', 'intro'], ['h', 'private']]],
            'private address' => [[['d', 'intro'], ['a', '34550:' . str_repeat('b', 64) . ':group']]],
            'malformed address' => [[['d', 'intro'], ['a', 'malformed']]],
        ];
    }

    public function testHiddenAndMutedAuthorsRemainInaccessible(): void
    {
        $coordinate = '30041:' . str_repeat('a', 64) . ':intro';
        foreach ([$this->controller(isHidden: true), $this->controller(muted: [str_repeat('a', 64)])] as $controller) {
            self::assertSame(404, $controller->fetchChapter($this->request(['coordinate' => $coordinate]))->getStatusCode());
            self::assertSame(404, $controller->status(new Request(query: ['coordinate' => $coordinate]))->getStatusCode());
        }
    }

    public function testUnexpectedAccessLookupFailureIsLoggedAndDenied(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with('Chapter fetch access check failed; denying request.', self::callback(
                static fn (array $context): bool => ($context['exception'] ?? null) instanceof \RuntimeException,
            ));
        $controller = $this->controller(logger: $logger, failMuteLookup: true);
        $response = $controller->fetchChapter($this->request(['coordinate' => '30041:' . str_repeat('a', 64) . ':intro']));
        self::assertSame(404, $response->getStatusCode());
        self::assertStringNotContainsString('database failure', $response->getContent());
    }

    public function testEmptyIdentifierIsAValidCoordinate(): void
    {
        $coordinate = '30041:' . str_repeat('a', 64) . ':';
        $controller = $this->controller($this->event([['d', '']]));
        self::assertSame('ready', json_decode($controller->status(new Request(query: ['coordinate' => $coordinate]))->getContent(), true)['status']);
        self::assertSame('ready', json_decode($controller->fetchChapter($this->request(['coordinate' => $coordinate]))->getContent(), true)['status']);
        self::assertSame(403, $this->controller()->fetchChapter($this->request(['coordinate' => $coordinate]))->getStatusCode());
    }

    public function testMissingStatusIsReadOnly(): void
    {
        $controller = $this->controller();
        $coordinate = '30041:' . str_repeat('a', 64) . ':intro';
        self::assertSame('missing', json_decode($controller->status(new Request(query: ['coordinate' => $coordinate]))->getContent(), true)['status']);
    }

    private function controller(?Event $event = null, bool $isHidden = false, array $muted = [], ?LoggerInterface $logger = null, bool $failMuteLookup = false): ChapterFetchController
    {
        $events = $this->createMock(EventRepository::class);
        $events->method('findByNaddr')->willReturn($event);
        $authors = $this->createMock(ContentAuthorAccessPolicy::class);
        $hidden = $this->createMock(HiddenCoordinateRepository::class);
        $hidden->method('isHidden')->willReturn($isHidden);
        $mutes = $this->createMock(UserMuteListService::class);
        if ($failMuteLookup) {
            $mutes->method('getMutedPubkeysStrict')->willThrowException(new \RuntimeException('database failure'));
        } else {
            $mutes->method('getMutedPubkeysStrict')->willReturn($muted);
        }
        $security = $this->createMock(Security::class);
        $access = new EventPreviewAccessPolicy(
            $authors, $this->createMock(DeletedEventRepository::class), $hidden,
            new RecordIdentityService(), $security, $mutes, new NostrKeyService(), new NullLogger(),
            (new \ReflectionClass(ArticleAccessService::class))->newInstanceWithoutConstructor(),
        );
        $controller = new class($events, $authors, $access, $hidden, $mutes, new NostrKeyService(), $logger ?? new NullLogger()) extends ChapterFetchController {
            public ?UserInterface $user = null;
            public bool $validCsrf = true;
            protected function getUser(): ?UserInterface { return $this->user; }
            protected function isCsrfTokenValid(string $id, ?string $token): bool { return $this->validCsrf; }
        };
        $controller->user = $this->user();
        return $controller;
    }

    private function event(array $tags): Event
    {
        $event = new Event();
        $event->setId(str_repeat('b', 64));
        $event->setPubkey(str_repeat('a', 64));
        $event->setKind(30041);
        $event->setCreatedAt(123);
        $event->setTags($tags);
        return $event;
    }

    private function user(): UserInterface
    {
        $user = $this->createMock(UserInterface::class);
        $user->method('getUserIdentifier')->willReturn(str_repeat('c', 64));
        return $user;
    }

    private function request(array $data): Request
    {
        return new Request(content: json_encode($data, JSON_THROW_ON_ERROR));
    }
}
