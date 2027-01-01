<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Bookshelf\BookshelfBookPresentation;
use App\Bookshelf\BookshelfDirectoryBooks;
use App\Bookshelf\BookshelfIndex;
use App\Controller\Bookshelf\MyBooksController;
use App\Entity\Event;
use App\Entity\User;
use App\Repository\DeletedEventRepository;
use App\Repository\EventRepository;
use App\Repository\HiddenCoordinateRepository;
use App\Service\EventWorkspace\DriveMountAccess;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\UserMuteListService;
use DecentNewsroom\BookshelfBundle\Contract\DirectoryEventStoreInterface;
use DecentNewsroom\BookshelfBundle\Service\Bookshelf\BookshelfDirectoryService;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Twig\Environment;

final class BookshelfShelfControllerTest extends TestCase
{
    private const OWNER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const OLD = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const NEW = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
    private const NAME = ' Poésie: 随筆 & co ';

    public function testSupersededLinkRedirectsToTheCurrentRevision(): void
    {
        $response = $this->open(['name' => self::NAME], [$this->shelf(self::NEW)]);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/bookshelf/shelves/' . self::NEW . '?name=' . rawurlencode(self::NAME), $response->headers->get('Location'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testAnExistingOldRevisionStillOpens(): void
    {
        $response = $this->open(['name' => self::NAME], [$this->shelf(self::OLD), $this->shelf(self::NEW)], expectedId: self::OLD);
        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * @dataProvider missingCases
     * @param array<string, mixed> $query
     * @param list<list<string>> $tags
     */
    public function testUnresolvableLinksAreNotFound(array $query, array $tags = [], bool $hidden = false): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->open($query, [$this->shelf(self::NEW, $tags)], $hidden);
    }

    /** @return iterable<string, array<int, mixed>> */
    public static function missingCases(): iterable
    {
        yield 'no name' => [[]];
        yield 'empty name' => [['name' => '']];
        yield 'array name' => [['name' => [self::NAME]]];
        yield 'invalid UTF-8' => [['name' => "\xff"]];
        yield 'NUL byte' => [['name' => "a\0"]];
        yield 'different d' => [['name' => trim(self::NAME)]];
        yield 'not a shelf' => [['name' => self::NAME], [['a', '30045:' . self::OWNER . ':Folder']]];
        yield 'hidden' => [['name' => self::NAME], [], true];
    }

    /**
     * @param array<string, mixed> $query
     * @param list<Event> $stored
     */
    private function open(array $query, array $stored, bool $hide = false, ?string $expectedId = null): Response
    {
        $events = $this->createMock(EventRepository::class);
        $events->method('findOneBy')->willReturnCallback(static function (array $criteria) use ($stored): ?Event {
            foreach ($stored as $event) {
                if ($event->getId() === $criteria['id'] && $event->getKind() === $criteria['kind']) {
                    return $event;
                }
            }

            return null;
        });
        $events->method('findLatestBySignedCoordinate')->willReturnCallback(
            static fn (int $kind, string $pubkey, string $d): ?Event =>
                $kind === 30045 && $pubkey === self::OWNER && $d === self::NAME ? end($stored) : null,
        );
        $hidden = $this->createMock(HiddenCoordinateRepository::class);
        $hidden->method('findHiddenCoordinates')->willReturn($hide ? ['30045:' . self::OWNER . ':' . self::NAME] : []);

        $user = new User();
        $user->setNpub(PublicKey::fromHex(self::OWNER)->toBech32());
        $storage = new TokenStorage();
        $storage->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_USER']));
        $router = $this->createMock(RouterInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $route, array $params): string =>
            '/bookshelf/shelves/' . $params['eventId'] . '?name=' . rawurlencode($params['name']));
        $twig = $this->createMock(Environment::class);
        $twig->expects($expectedId !== null ? self::once() : self::never())->method('render')
            ->with('bookshelf/shelf.html.twig', self::callback(static fn (array $context): bool =>
                $context['eventId'] === $expectedId && $context['identifier'] === self::NAME
                && $context['shelfTitle'] === 'Essays' && $context['missingReferences'] === []))
            ->willReturn('shelf');
        $container = new Container();
        $container->set('security.token_storage', $storage);
        $container->set('router', $router);
        $container->set('twig', $twig);
        $controller = new MyBooksController();
        $controller->setContainer($container);

        return $controller->shelf(
            self::OLD,
            new Request($query),
            new DriveMountAccess(
                $events, $this->createStub(DeletedEventRepository::class), $hidden,
                $this->createStub(ContentAuthorAccessPolicy::class), $this->createStub(UserMuteListService::class), new NullLogger(),
            ),
            new BookshelfDirectoryService($this->createStub(DirectoryEventStoreInterface::class)),
            new BookshelfDirectoryBooks(
                $this->createStub(BookshelfIndex::class), $events, new BookshelfBookPresentation(), new NullLogger(),
                $this->createStub(ContentAuthorAccessPolicy::class), $this->createStub(HiddenCoordinateRepository::class),
            ),
            $events,
        );
    }

    /** @param list<list<string>> $tags */
    private function shelf(string $id, array $tags = []): Event
    {
        $event = new Event();
        $event->setId($id);
        $event->setKind(30045);
        $event->setPubkey(self::OWNER);
        $event->setCreatedAt(100);
        $event->setTags([['d', self::NAME], ['title', 'Essays'], ...$tags]);

        return $event;
    }
}
