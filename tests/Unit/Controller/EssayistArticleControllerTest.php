<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\EssayistArticleController;
use App\Entity\User;
use App\Enum\RolesEnum;
use App\Entity\Article;
use App\Repository\ArticleRepository;
use App\Service\Essayist\EssayistFeedService;
use App\Util\CommonMark\Converter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;

final class EssayistArticleControllerTest extends TestCase
{
    /** @dataProvider denied */
    public function testDeniedUsersNeverQueryRelay(?array $roles): void
    {
        $controller = $this->controller($roles);
        $feed = $this->createMock(EssayistFeedService::class);
        $feed->expects(self::never())->method('article');
        $response = $controller->read(str_repeat('a', 64), $feed, $this->createMock(ArticleRepository::class), $this->createMock(Converter::class), new NullLogger());
        self::assertSame(302, $response->getStatusCode());
    }

    public function denied(): array { return [[null], [[]], [[RolesEnum::ESSAYIST_CANDIDATE->value]]]; }

    public function testMissingOrSuppressedArticleIsNotFound(): void
    {
        $feed = $this->createMock(EssayistFeedService::class);
        $feed->method('article')->willReturn(null);
        $this->expectException(NotFoundHttpException::class);
        $this->controller([RolesEnum::ESSAYIST_MEMBER->value])->read(
            str_repeat('a', 64), $feed, $this->createMock(ArticleRepository::class), $this->createMock(Converter::class), new NullLogger(),
        );
    }

    public function testRelayErrorIsUnavailableNotNotFound(): void
    {
        $feed = $this->createMock(EssayistFeedService::class);
        $feed->method('article')->willThrowException(new \RuntimeException('relay timeout'));
        $response = $this->controller(['ROLE_ADMIN'])->read(str_repeat('a', 64), $feed, $this->createMock(ArticleRepository::class), $this->createMock(Converter::class), new NullLogger());
        self::assertSame(503, $response->getStatusCode());
        self::assertStringContainsString('essayist.feed.unavailable', $response->getContent());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    public function testExactLocalRevisionUsesCanonicalReader(): void
    {
        $id = str_repeat('a', 64);
        $feed = $this->createMock(EssayistFeedService::class);
        $feed->method('article')->willReturn($this->data($id));
        $local = $this->createMock(ArticleRepository::class);
        $local->expects(self::once())->method('findOneBy')->with([
            'slug' => 'essay', 'pubkey' => str_repeat('b', 64), 'kind' => \App\Enum\KindsEnum::LONGFORM,
        ], ['createdAt' => 'DESC'])->willReturn((new Article())->setEventId($id));
        $converter = $this->createMock(Converter::class);
        $converter->expects(self::never())->method('convertToHTML');
        $response = $this->controller([RolesEnum::ESSAYIST_MEMBER->value])->read($id, $feed, $local, $converter, new NullLogger());
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/essayist', $response->headers->get('Location'));
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    public function testStaleLocalRevisionRendersRelayContent(): void
    {
        $id = str_repeat('a', 64);
        $feed = $this->createMock(EssayistFeedService::class);
        $feed->method('article')->willReturn($this->data($id));
        $local = $this->createMock(ArticleRepository::class);
        $local->method('findOneBy')->willReturn((new Article())->setEventId(str_repeat('c', 64)));
        $converter = $this->createMock(Converter::class);
        $converter->method('withLocalRendering')->willReturnCallback(static fn (callable $read): mixed => $read());
        $converter->expects(self::once())->method('convertToHTML')->with('relay revision', 'markdown', 30023, [], false)->willReturn('relay revision');
        $response = $this->controller([RolesEnum::ESSAYIST_MEMBER->value])->read($id, $feed, $local, $converter, new NullLogger());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('relay revision', $response->getContent());
    }

    private function data(string $id): array
    {
        return [
            'article' => (object) ['id' => $id, 'slug' => 'essay', 'pubkey' => str_repeat('b', 64), 'npub' => 'npub'],
            'content' => 'relay revision', 'tags' => [], 'author' => null,
        ];
    }

    private function controller(?array $roles): EssayistArticleController
    {
        $container = new Container();
        $storage = new TokenStorage();
        if ($roles !== null) {
            $user = (new User())->setRoles($roles);
            $storage->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        }
        $container->set('security.token_storage', $storage);
        $router = $this->createMock(UrlGeneratorInterface::class);
        $router->method('generate')->willReturn('/essayist');
        $container->set('router', $router);
        $twig = new Environment(new ArrayLoader([
            'essayist/article_unavailable.html.twig' => "{{ 'essayist.feed.unavailable'|trans }}",
            'essayist/article.html.twig' => '{{ content }}',
        ]));
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));
        $container->set('twig', $twig);
        $controller = new EssayistArticleController();
        $controller->setContainer($container);
        return $controller;
    }
}
