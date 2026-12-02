<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Reader\RelayFeedController;
use App\Message\StartRelayFeedMessage;
use App\Service\Nostr\RelayFeedBufferService;
use App\Service\Nostr\RelayRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class RelayFeedControllerTest extends TestCase
{
    private const KEY = '0123456789abcdef';
    private const RELAY = 'wss://relay.example';

    /** @dataProvider activityCases */
    public function testShowingBufferedFeedNeverRenewsActivity(bool $active): void
    {
        $buffer = $this->readOnlyBuffer();
        $buffer->method('getRelayUrl')->with(self::KEY)->willReturn(self::RELAY);
        $buffer->method('isActive')->with(self::KEY)->willReturn($active);
        $buffer->method('getBuffer')->with(self::KEY)->willReturn([
            ['d_tag' => 'article', 'title' => 'Cached'],
            ['d_tag' => ''],
        ]);
        $controller = $this->getMockBuilder(RelayFeedController::class)->onlyMethods(['render'])->getMock();
        $controller->expects(self::once())->method('render')->with(
            'relay_feed/feed.html.twig',
            self::callback(static fn (array $data): bool => $data['feed_active'] === $active
                && $data['articles'] === [['d_tag' => 'article', 'title' => 'Cached']]
                && $data['mercure_topic'] === '/relay-feed/' . self::KEY),
        )->willReturn(new Response());

        self::assertSame(200, $controller->show(self::KEY, $buffer)->getStatusCode());
    }

    /** @dataProvider activityCases */
    public function testStatusIncludingLegacyKeepaliveNeverRenewsActivity(bool $active): void
    {
        $buffer = $this->readOnlyBuffer();
        $buffer->method('getRelayUrl')->willReturn(self::RELAY);
        $buffer->method('isActive')->willReturn($active);

        $response = (new RelayFeedController())->keepalive(self::KEY, $buffer);

        self::assertSame(['ok' => true, 'active' => $active], json_decode($response->getContent(), true));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public static function activityCases(): iterable
    {
        yield 'existing subscription' => [true];
        yield 'expired subscription' => [false];
    }

    public function testExpiredStatusDoesNotResurrectFeed(): void
    {
        $buffer = $this->readOnlyBuffer();
        $buffer->method('getRelayUrl')->willReturn(null);
        $buffer->expects(self::never())->method('isActive');

        $response = (new RelayFeedController())->keepalive(self::KEY, $buffer);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(false, json_decode($response->getContent(), true)['active']);
    }

    public function testExpiredPageDoesNotStartSubscription(): void
    {
        $buffer = $this->readOnlyBuffer();
        $buffer->method('getRelayUrl')->willReturn(null);
        $this->expectException(NotFoundHttpException::class);
        (new RelayFeedController())->show(self::KEY, $buffer);
    }

    public function testIndexOnlyRendersConfiguredRelays(): void
    {
        $controller = $this->getMockBuilder(RelayFeedController::class)->onlyMethods(['render'])->getMock();
        $controller->expects(self::once())->method('render')->with(
            'relay_feed/index.html.twig',
            self::callback(static fn (array $data): bool => $data['allowed_relays'] === [self::RELAY]),
        )->willReturn(new Response());

        self::assertSame(200, $controller->index($this->registry())->getStatusCode());
    }

    /** @dataProvider deniedStartCases */
    public function testStartRejectsUnauthenticatedOrInvalidCsrf(bool $authenticated, bool $validCsrf): void
    {
        $controller = $this->startController($authenticated, $validCsrf);
        $buffer = $this->readOnlyBuffer();
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $this->expectException(AccessDeniedException::class);

        $controller->start($this->startRequest(), $buffer, $bus, $this->registry());
    }

    public static function deniedStartCases(): iterable
    {
        yield 'guest even with token' => [false, true];
        yield 'signed in without valid token' => [true, false];
    }

    public function testStartAndResumeRequireExplicitValidatedPost(): void
    {
        $controller = $this->startController(true, true);
        $controller->expects(self::once())->method('isCsrfTokenValid')->with('relay_feed_start', 'token')->willReturn(true);
        $controller->expects(self::once())->method('redirectToRoute')->with('relay_feed_show', ['key' => self::KEY])
            ->willReturn(new RedirectResponse('/relay-feed/' . self::KEY));
        $buffer = $this->createMock(RelayFeedBufferService::class);
        $buffer->expects(self::once())->method('makeKey')->with(self::RELAY)->willReturn(self::KEY);
        $buffer->expects(self::once())->method('storeRelayUrl')->with(self::KEY, self::RELAY);
        $buffer->expects(self::once())->method('markActive')->with(self::KEY);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->with(self::callback(
            static fn (StartRelayFeedMessage $message): bool => $message->relayUrl === self::RELAY && $message->relayKey === self::KEY,
        ))->willReturn(new Envelope(new \stdClass()));

        self::assertSame(302, $controller->start($this->startRequest(), $buffer, $bus, $this->registry())->getStatusCode());
    }

    public function testDisallowedRelayCannotBeStartedEvenWithValidToken(): void
    {
        $controller = $this->startController(true, true);
        $controller->expects(self::once())->method('render')->with(
            'relay_feed/index.html.twig',
            self::callback(static fn (array $data): bool => $data['error'] === 'relay_feed.error_not_allowed'),
        )->willReturn(new Response());
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $request = Request::create('/relay-feed', 'POST', ['_token' => 'token', 'relay_url' => 'wss://untrusted.example']);

        $controller->start($request, $this->readOnlyBuffer(), $bus, $this->registry());
    }

    private function readOnlyBuffer(): RelayFeedBufferService
    {
        $buffer = $this->createMock(RelayFeedBufferService::class);
        foreach (['markActive', 'storeRelayUrl', 'pushToBuffer', 'markSeen'] as $method) {
            $buffer->expects(self::never())->method($method);
        }

        return $buffer;
    }

    private function startController(bool $authenticated, bool $validCsrf): RelayFeedController
    {
        $controller = $this->getMockBuilder(RelayFeedController::class)
            ->onlyMethods(['getUser', 'isCsrfTokenValid', 'render', 'redirectToRoute'])->getMock();
        $controller->method('getUser')->willReturn($authenticated ? new InMemoryUser('viewer', null, ['ROLE_USER']) : null);
        $controller->method('isCsrfTokenValid')->willReturn($validCsrf);

        return $controller;
    }

    private function startRequest(): Request
    {
        return Request::create('/relay-feed', 'POST', ['_token' => 'token', 'relay_url' => self::RELAY . '/']);
    }

    private function registry(): RelayRegistry
    {
        return new RelayRegistry(new NullLogger(), contentRelays: [self::RELAY]);
    }
}
