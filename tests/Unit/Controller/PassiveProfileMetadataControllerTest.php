<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Administration\EssayistAdminController;
use App\Controller\Administration\RoleController;
use App\Controller\Newsroom\FollowsController;
use App\Dto\UserMetadata;
use App\Entity\Article;
use App\Entity\Event;
use App\Entity\User;
use App\Enum\KindsEnum;
use App\Enum\RolesEnum;
use App\Repository\ArticleRepository;
use App\Repository\EventRepository;
use App\Repository\UserEntityRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Essayist\EssayistMembershipCacheService;
use App\Service\Nostr\NostrClient;
use App\Service\ProfileUpdateDispatcher;
use Doctrine\ORM\EntityManagerInterface;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class PassiveProfileMetadataControllerTest extends TestCase
{
    private const PUBKEY = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public static function metadataSources(): iterable
    {
        yield 'cold' => ['missing'];
        yield 'Redis' => ['cached'];
        yield 'database' => ['database'];
    }

    /** @dataProvider metadataSources */
    public function testEssayistListsPreserveMembersAndArticleCounts(string $source): void
    {
        $user = $this->user();
        $users = $this->createMock(UserEntityRepository::class);
        $users->expects(self::exactly(2))->method('findByRoleWithQuery')
            ->willReturnCallback(static function (string $role) use ($user): array {
                self::assertContains($role, [RolesEnum::ESSAYIST_MEMBER->value, RolesEnum::ESSAYIST_CANDIDATE->value]);
                return [$user];
            });
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::once())->method('countArticlesByPubkeys')->with([self::PUBKEY])
            ->willReturn([self::PUBKEY => 7]);
        $controller = $this->getMockBuilder(EssayistAdminController::class)
            ->setConstructorArgs([(new \ReflectionClass(EssayistMembershipCacheService::class))->newInstanceWithoutConstructor()])
            ->onlyMethods(['render'])->getMock();
        $controller->expects(self::once())->method('render')
            ->willReturnCallback(function (string $view, array $parameters) use ($source, $user): Response {
                self::assertSame('admin/essayist.html.twig', $view);
                foreach (['members', 'candidates'] as $list) {
                    self::assertSame($user, $parameters[$list][0]['user']);
                    self::assertSame($user->getNpub(), $parameters[$list][0]['npub']);
                    self::assertEquals($this->expectedMetadata($source)->toStdClass(), $parameters[$list][0]['metadata']);
                }
                self::assertSame(7, $parameters['candidates'][0]['articleCount']);
                return new Response();
            });

        $controller->index($users, $articles, $this->metadataCache($source));
    }

    /** @dataProvider metadataSources */
    public function testRolesListPreservesUsersAndMetadata(string $source): void
    {
        $user = $this->user();
        $users = $this->createMock(UserEntityRepository::class);
        $users->method('countUsersWithAnyRoles')->willReturn(1);
        $users->expects(self::once())->method('findUsersWithAnyRolesPaginated')->with(20, 0)->willReturn([$user]);
        $controller = $this->getMockBuilder(RoleController::class)->onlyMethods(['render'])->getMock();
        $controller->expects(self::once())->method('render')
            ->willReturnCallback(function (string $view, array $parameters) use ($source, $user): Response {
                self::assertSame('admin/roles_users.html.twig', $view);
                self::assertSame($user, $parameters['usersWithRoles'][0]['user']);
                self::assertSame($user->getNpub(), $parameters['usersWithRoles'][0]['npub']);
                self::assertEquals($this->expectedMetadata($source)->toStdClass(), $parameters['usersWithRoles'][0]['metadata']);
                self::assertSame(1, $parameters['pager']->getNbResults());
                return new Response();
            });

        $controller->usersWithRoles(new Request(), $users, $this->metadataCache($source));
    }

    /** @dataProvider metadataSources */
    public function testFollowsPagePreservesArticlesAndMetadata(string $source): void
    {
        $user = $this->user();
        $event = new Event();
        $event->setTags([['p', self::PUBKEY]]);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findLatestByPubkeyAndKind')
            ->with(self::PUBKEY, KindsEnum::FOLLOWS->value)->willReturn($event);
        $article = (new Article())->setPubkey(self::PUBKEY)->setSlug('article');
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::once())->method('findLatestByPubkeys')->with([self::PUBKEY], 50)->willReturn([$article]);
        $controller = $this->getMockBuilder(FollowsController::class)->onlyMethods(['getUser', 'render'])->getMock();
        $controller->method('getUser')->willReturn($user);
        $controller->expects(self::once())->method('render')
            ->willReturnCallback(function (string $view, array $parameters) use ($source, $article): Response {
                self::assertSame('follows/index.html.twig', $view);
                self::assertTrue($parameters['isLoggedIn']);
                self::assertSame([$article], $parameters['articles']);
                self::assertSame(1, $parameters['followCount']);
                self::assertFalse($parameters['followListMissing']);
                self::assertEquals($this->expectedMetadata($source)->toStdClass(), $parameters['authorsMetadata'][self::PUBKEY]);
                return new Response();
            });

        $controller->index($articles, $events, $this->metadataCache($source), new NullLogger());
    }

    /** @dataProvider followsStates */
    public function testFollowsLocalMissEmptyAndFailure(string $state): void
    {
        $events = $this->createMock(EventRepository::class);
        $query = $events->expects(self::once())->method('findLatestByPubkeyAndKind')
            ->with(self::PUBKEY, KindsEnum::FOLLOWS->value);
        if ($state === 'error') {
            $query->willThrowException(new \RuntimeException('database unavailable'));
        } elseif ($state === 'empty') {
            $event = new Event();
            $event->setTags([]);
            $query->willReturn($event);
        } else {
            $query->willReturn(null);
        }
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::never())->method('findLatestByPubkeys');
        $controller = $this->getMockBuilder(FollowsController::class)->onlyMethods(['getUser', 'render'])->getMock();
        $controller->method('getUser')->willReturn($this->user());
        $controller->expects(self::once())->method('render')->willReturnCallback(
            static function (string $view, array $parameters) use ($state): Response {
                self::assertSame('follows/index.html.twig', $view);
                self::assertSame([], $parameters['articles']);
                if ($state === 'error') {
                    self::assertSame('follows.list_error', $parameters['error']);
                    self::assertArrayNotHasKey('followListMissing', $parameters);
                    self::assertArrayNotHasKey('followCount', $parameters);
                } else {
                    self::assertSame($state === 'missing', $parameters['followListMissing']);
                    self::assertSame(0, $parameters['followCount']);
                }
                return new Response();
            },
        );
        $controller->index($articles, $events, $this->metadataCache('missing'), new NullLogger());
    }

    public static function followsStates(): iterable
    {
        yield ['missing'];
        yield ['empty'];
        yield ['error'];
    }

    public function testFollowRepositoryFailureRendersTranslatedError(): void
    {
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findLatestByPubkeyAndKind')
            ->with(self::PUBKEY, KindsEnum::FOLLOWS->value)
            ->willThrowException(new \RuntimeException('database unavailable'));
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::never())->method('findLatestByPubkeys');
        $controller = $this->getMockBuilder(FollowsController::class)->onlyMethods(['getUser', 'render'])->getMock();
        $controller->method('getUser')->willReturn($this->user());
        $translations = Yaml::parseFile(dirname(__DIR__, 3) . '/translations/messages.en.yaml');
        $twig = new Environment(new ChainLoader([
            new ArrayLoader(['layout.html.twig' => '{% block body %}{% endblock %}']),
            new FilesystemLoader(dirname(__DIR__, 3) . '/templates'),
        ]));
        $twig->addFilter(new TwigFilter('trans', static function (string $key) use ($translations): string {
            $value = $translations;
            foreach (explode('.', $key) as $part) {
                $value = $value[$part];
            }
            return $value;
        }));
        $twig->addFunction(new TwigFunction('path', static fn(string $route): string => '/' . $route));
        $controller->expects(self::once())->method('render')->willReturnCallback(
            static fn(string $view, array $parameters): Response => new Response($twig->render($view, $parameters)),
        );

        $response = $controller->index($articles, $events, $this->metadataCache('missing'), new NullLogger());

        self::assertStringContainsString($translations['follows']['list_error'], $response->getContent());
        self::assertStringNotContainsString($translations['follows']['list_missing'], $response->getContent());
        self::assertStringNotContainsString($translations['follows']['noFollows'], $response->getContent());
    }

    public function testAnonymousFollowsDoesNotReadEvents(): void
    {
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::never())->method('findLatestByPubkeyAndKind');
        $controller = $this->getMockBuilder(FollowsController::class)->onlyMethods(['getUser', 'render'])->getMock();
        $controller->method('getUser')->willReturn(null);
        $controller->expects(self::once())->method('render')->willReturnCallback(
            static function (string $view, array $parameters): Response {
                self::assertFalse($parameters['isLoggedIn']);
                return new Response();
            },
        );
        $controller->index($this->createMock(ArticleRepository::class), $events, $this->metadataCache('missing'), new NullLogger());
    }

    private function metadataCache(string $source): RedisCacheService
    {
        $pool = new ArrayAdapter();
        if ($source === 'cached') {
            $pool->save($pool->getItem('0_' . self::PUBKEY)->set($this->expectedMetadata($source)));
        }
        $users = $this->createMock(UserEntityRepository::class);
        $user = $this->user();
        $user->setName('Local writer');
        $users->method('findByNpubs')->willReturn($source === 'database' ? [$user] : []);
        $dispatcher = $this->createMock(ProfileUpdateDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $dispatcher->expects(self::never())->method('dispatchBatch');
        $relay = $this->createMock(NostrClient::class);
        $relay->expects(self::never())->method('fetchUserContext');
        $relay->expects(self::never())->method('getPubkeyMetadata');
        $relay->expects(self::never())->method('getMetadataForPubkeys');
        return new RedisCacheService(
            $relay, $pool, $this->createMock(EntityManagerInterface::class),
            new NullLogger(), $dispatcher, $users,
        );
    }

    private function expectedMetadata(string $source): UserMetadata
    {
        return $source === 'missing' ? UserMetadata::createDefault(self::PUBKEY) : new UserMetadata(name: 'Local writer');
    }

    private function user(): User
    {
        $user = new User();
        $user->setNpub(PublicKey::fromHex(self::PUBKEY)->toBech32());
        return $user;
    }
}
