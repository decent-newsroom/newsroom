<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Api\ProfileMetadataController;
use App\Dto\UserMetadata;
use App\Service\Cache\RedisCacheService;
use App\Service\Nostr\NostrKeyService;
use App\Service\ProfileUpdateDispatcher;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\UserMuteListService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

final class ProfileMetadataControllerTest extends TestCase
{
    private const AUTHOR = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testMissingProfileIsQueuedOnlyOnPost(): void
    {
        $controller = $this->controller();
        $cache = $this->createMock(RedisCacheService::class);
        $cache->method('getMetadata')->willReturn(UserMetadata::createDefault(self::AUTHOR));
        $dispatcher = $this->createMock(ProfileUpdateDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->with(self::AUTHOR)->willReturn(true);
        $authors = $this->createMock(ContentAuthorAccessPolicy::class);
        $mutes = $this->createMock(UserMuteListService::class);
        $keys = new NostrKeyService();
        $npub = $keys->convertPublicKeyToBech32(self::AUTHOR);

        self::assertSame(204, $controller($npub, Request::create('/', 'POST'), $cache, $dispatcher, $authors, $mutes, $keys)->getStatusCode());
        self::assertSame(204, $controller($npub, Request::create('/', 'GET'), $cache, $dispatcher, $authors, $mutes, $keys)->getStatusCode());
    }

    public function testPersonalMutePreventsDispatch(): void
    {
        $controller = $this->controller(str_repeat('b', 64));
        $dispatcher = $this->createMock(ProfileUpdateDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $mutes = $this->createMock(UserMuteListService::class);
        $mutes->method('getMutedPubkeysStrict')->willReturn([self::AUTHOR]);
        $keys = new NostrKeyService();
        $this->expectException(NotFoundHttpException::class);
        $controller($keys->convertPublicKeyToBech32(self::AUTHOR), Request::create('/', 'POST'), $this->createMock(RedisCacheService::class), $dispatcher, $this->createMock(ContentAuthorAccessPolicy::class), $mutes, $keys);
    }

    public function testInstanceSuppressionPreventsDispatch(): void
    {
        $authors = $this->createMock(ContentAuthorAccessPolicy::class);
        $authors->method('isSuppressed')->willReturn(true);
        $dispatcher = $this->createMock(ProfileUpdateDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $keys = new NostrKeyService();
        $this->expectException(NotFoundHttpException::class);
        ($this->controller())($keys->convertPublicKeyToBech32(self::AUTHOR), Request::create('/', 'POST'), $this->createMock(RedisCacheService::class), $dispatcher, $authors, $this->createMock(UserMuteListService::class), $keys);
    }

    public function testAvailableMetadataRendersTheUpdatedHeader(): void
    {
        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())->method('render')->with(
            'partial/_author-section.html.twig',
            self::callback(static fn (array $vars): bool => $vars['author']->name === 'Alice'),
        )->willReturn('<h1>Alice</h1>');
        $controller = $this->controller(twig: $twig);
        $cache = $this->createMock(RedisCacheService::class);
        $cache->method('getMetadata')->willReturn(new UserMetadata(name: 'Alice'));
        $dispatcher = $this->createMock(ProfileUpdateDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $keys = new NostrKeyService();
        $response = $controller($keys->convertPublicKeyToBech32(self::AUTHOR), Request::create('/', 'GET'), $cache, $dispatcher, $this->createMock(ContentAuthorAccessPolicy::class), $this->createMock(UserMuteListService::class), $keys);
        self::assertSame('<h1>Alice</h1>', $response->getContent());
    }

    private function controller(?string $viewer = null, ?Environment $twig = null): ProfileMetadataController
    {
        $storage = $this->createMock(TokenStorageInterface::class);
        if ($viewer !== null) {
            $user = $this->createMock(UserInterface::class);
            $user->method('getUserIdentifier')->willReturn($viewer);
            $token = $this->createMock(TokenInterface::class);
            $token->method('getUser')->willReturn($user);
            $storage->method('getToken')->willReturn($token);
        }
        $csrf = $this->createMock(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturn(true);
        $container = new Container();
        $container->set('security.token_storage', $storage);
        $container->set('security.csrf.token_manager', $csrf);
        if ($twig !== null) {
            $container->set('twig', $twig);
        }
        $controller = new ProfileMetadataController();
        $controller->setContainer($container);
        return $controller;
    }
}
