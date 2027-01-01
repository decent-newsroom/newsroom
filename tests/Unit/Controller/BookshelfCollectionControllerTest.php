<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Bookshelf\BookshelfCollection;
use App\Bookshelf\BookshelfEventPublisher;
use App\Bookshelf\BookshelfEventStore;
use App\Bookshelf\BookshelfRemoteRevision;
use App\Controller\Bookshelf\BookshelfCollectionController;
use App\Entity\Event;
use App\Entity\User;
use App\Repository\EventRepository;
use App\Repository\HiddenCoordinateRepository;
use App\Service\GenericEventProjector;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrSigner;
use App\Service\Nostr\UserRelayListService;
use App\Tests\Unit\Support\HighlightSourceVisibilityFactory;
use DecentNewsroom\BookshelfBundle\Service\Bookshelf\BookshelfDirectoryService;
use Doctrine\DBAL\DriverManager;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use Innis\Nostr\Core\Infrastructure\Adapter\Secp256k1SignatureAdapter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class BookshelfCollectionControllerTest extends TestCase
{
    use HighlightSourceVisibilityFactory;

    private const AUTHOR = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const BOOK = ['a', '30040:' . self::AUTHOR . ':Part:One', 'wss://books.example', self::AUTHOR];
    private const NAME = '  Poésie: 随筆  ';

    public function testListsOnlyCompatibleCurrentReadableShelvesAndPreservesTags(): void
    {
        $events = $this->createMock(EventRepository::class);
        $tags = [['title', 'Extra metadata'], ['d', self::NAME], self::BOOK, ['e', str_repeat('b', 64)]];
        $items = [
            $this->directory($tags),
            $this->directory([['d', 'my-book-collection']]),
            $this->directory([['d', 'other'], ['a', '30045:' . self::AUTHOR . ':Folder']]),
            $this->directory([['d', 'hidden']]),
            $this->directory([['d', 'scoped'], ['h', 'private']]),
            $this->directory([['d', 'sensitive'], ['content-warning']]),
        ];
        $events->expects(self::once())->method('iterateReadingNookEvents')
            ->with(self::AUTHOR, [30045], false)
            ->willReturnCallback(static function () use ($items): \Generator { yield from $items; });
        $hidden = $this->createMock(HiddenCoordinateRepository::class);
        $hidden->method('findHiddenCoordinates')->willReturn(['30045:' . self::AUTHOR . ':hidden']);
        $response = $this->controller($events, self::AUTHOR, $hidden)->shelves();
        $data = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame(self::AUTHOR, $data['pubkey']);
        self::assertCount(1, $data['shelves']);
        self::assertSame(self::NAME, $data['shelves'][0]['identifier']);
        self::assertSame($tags, $data['shelves'][0]['tags']);
        self::assertSame('Extra metadata', $data['shelves'][0]['title']);
    }

    public function testMyBooksCannotBeDisplacedByNewerCustomDirectories(): void
    {
        $events = $this->createMock(EventRepository::class);
        $tags = [['d', BookshelfDirectoryService::IDENTIFIER], self::BOOK];
        $events->expects(self::once())->method('findLatestBySignedCoordinate')
            ->with(30045, self::AUTHOR, BookshelfDirectoryService::IDENTIFIER)->willReturn($this->directory($tags));
        $events->expects(self::never())->method('findAllByPubkeyAndKind');
        $service = new BookshelfDirectoryService(new BookshelfEventStore($events));
        self::assertSame($tags, $service->getEditableTagsForUser(self::AUTHOR));
    }

    public function testValidationAndExactSingleBookEdits(): void
    {
        $name = ['d', self::NAME];
        $metadata = ['description', 'Kept verbatim'];
        $exact = ['e', str_repeat('b', 64)];
        $shelf = $this->directory([$name, $metadata, $exact, self::BOOK]);
        self::assertTrue(BookshelfCollection::allowsChange(null, [$name]));
        self::assertTrue(BookshelfCollection::allowsChange(null, [$name, ['title', 'Poetry']]));
        self::assertTrue(BookshelfCollection::allowsChange(null, [$name, self::BOOK]));
        self::assertFalse(BookshelfCollection::allowsChange(null, [$name, $metadata]));
        self::assertTrue(BookshelfCollection::allowsChange($shelf, [$name, $metadata, self::BOOK]));
        self::assertTrue(BookshelfCollection::allowsChange($shelf, [$name, $metadata, $exact]));
        self::assertFalse(BookshelfCollection::allowsChange($shelf, [$name, $exact, self::BOOK]));
        self::assertFalse(BookshelfCollection::allowsChange($shelf, [$metadata, $name, self::BOOK]));
        self::assertFalse(BookshelfCollection::allowsChange($shelf, [...$shelf->getTags(), ['a', self::BOOK[1]]]));
        self::assertTrue(BookshelfCollection::allowsChange($shelf, [...$shelf->getTags(), ['a', self::BOOK[1] . ':II']]));
        self::assertTrue(BookshelfCollection::isShelf($this->directory([['d', 'root']])));
        foreach ([
            [], [['d', ' ']], [['d', str_repeat('a', 513)]], [$name, $name], [$name, ['a', 'bad']],
            [$name, ['e', 'bad']], [$name, ['a', self::BOOK[1], 'https://books.example']],
            [$name, ['a', self::BOOK[1], '', 'bad']], [$name, ...array_fill(0, 501, self::BOOK)],
        ] as $tags) {
            self::assertFalse(BookshelfCollection::isShelf($this->directory($tags)));
        }
    }

    public function testDisplayTitlePrefersTitleThenNameThenIdentifier(): void
    {
        $d = ['d', self::NAME];
        self::assertSame('Title', BookshelfCollection::title($this->directory([['name', 'Name'], $d, ['title', 'Title']])));
        self::assertSame('Name', BookshelfCollection::title($this->directory([$d, ['title', ' '], ['name', 'Name']])));
        self::assertSame(self::NAME, BookshelfCollection::title($this->directory([$d])));
    }

    public function testOnlyAnAppendedBookIdentifierIsLimited(): void
    {
        $book = static fn (int $length): array => ['a', '30040:' . self::AUTHOR . ':' . str_repeat('š', $length)];
        $name = ['d', self::NAME];
        self::assertTrue(BookshelfCollection::allowsChange(null, [$name, $book(512)]));
        self::assertFalse(BookshelfCollection::allowsChange(null, [$name, $book(513)]));
        $shelf = $this->directory([$name, $book(513)]);
        self::assertTrue(BookshelfCollection::allowsChange($shelf, [$name, $book(513), self::BOOK]));
        self::assertTrue(BookshelfCollection::allowsChange($shelf, [$name]));
    }

    /** @dataProvider publishCases */
    public function testSignedWrite(string $case, int $status): void
    {
        $signer = new NostrSigner(Secp256k1SignatureAdapter::create());
        $identifier = match ($case) {
            'reserved' => ' RooT ',
            'existing root' => 'root',
            default => self::NAME,
        };
        $name = ['d', $identifier];
        $metadata = ['title', 'Preserve me'];
        $tags = match ($case) {
            'create', 'unconfirmed', 'name taken', 'reserved', 'remote conflict' => [$name],
            'long book' => [$name, ['a', '30040:' . self::AUTHOR . ':' . str_repeat('b', 513)]],
            'first book' => [$name, self::BOOK],
            'my books' => [['d', BookshelfDirectoryService::IDENTIFIER]],
            'rewrite' => [$name, ['title', 'Rewritten'], self::BOOK],
            default => [$name, $metadata, self::BOOK],
        };
        $signed = json_decode($signer->signEphemeral(30045, $tags, '', 200), true, flags: JSON_THROW_ON_ERROR);
        $owner = $signed['pubkey'];
        $current = in_array($case, ['create', 'unconfirmed', 'first book', 'reserved', 'remote conflict', 'long book'], true) ? null : $this->directory([$name, $metadata], $owner);
        if ($case === 'name taken') {
            $current = $this->directory([$name, ['a', '30045:' . $owner . ':Folder']], $owner);
        }
        if ($case === 'tamper') {
            $signed['tags'][2][1] .= ':tampered';
        }
        $payload = ['event' => $signed, 'previousId' => in_array($case, ['stale', 'name taken'], true) ? null : $current?->getId()];
        $request = new Request(content: json_encode($payload, JSON_THROW_ON_ERROR));
        if ($case !== 'csrf') {
            $request->headers->set('X-CSRF-TOKEN', 'valid');
        }
        $events = $this->createMock(EventRepository::class);
        $stored = $this->directory($tags, $owner);
        $stored->setId($signed['id']);
        $events->method('findLatestBySignedCoordinate')->with(30045, $owner, $identifier)
            ->willReturnOnConsecutiveCalls($current, $case === 'unconfirmed' ? null : $stored);
        $controller = $this->controller($events, $case === 'foreign' ? self::AUTHOR : $owner);
        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects($status === 200 || $case === 'unconfirmed' ? self::once() : self::never())
            ->method('projectEventFromNostrEvent')->with((object) $signed, 'local')->willReturn($stored);
        $relays = $this->createMock(UserRelayListService::class);
        $relays->method('getRelaysForPublishing')->with($owner)->willReturn(['wss://relay.example']);
        $client = $this->createMock(NostrClient::class);
        $client->expects($status === 200 ? self::once() : self::never())->method('publishEvent')
            ->willReturn([['ok' => true], ['ok' => false]]);
        $remote = $this->createMock(BookshelfRemoteRevision::class);
        $remote->expects(in_array($case, ['csrf', 'foreign', 'tamper', 'my books', 'reserved'], true) ? self::never() : self::once())
            ->method('syncNewer')->with($owner, $identifier, $payload['previousId'])->willReturn($case === 'remote conflict');
        $response = $controller->publish(
            $request, new NostrEventVerifier($signer),
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $projector,
            new BookshelfEventPublisher($projector, $relays, $client), new NullLogger(), $remote,
        );
        self::assertSame($status, $response->getStatusCode(), $response->getContent());
        $result = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        if ($status === 409) {
            self::assertSame($case === 'name taken' ? 'name_taken' : 'shelf_conflict', $result['error']);
        }
        if ($case === 'reserved') {
            self::assertSame('reserved_name', $result['error']);
        }
        if ($case === 'long book') {
            self::assertSame('invalid_change', $result['error']);
        }
        if ($status === 200) {
            self::assertSame($signed['id'], $result['event_id']);
            self::assertSame(1, $result['relays_success']);
            self::assertSame('/bookshelf/shelves/' . $signed['id'] . '?name=' . rawurlencode($identifier), $result['url']);
        }
    }

    public static function publishCases(): iterable
    {
        foreach (['create' => 200, 'first book' => 200, 'append' => 200, 'csrf' => 403, 'foreign' => 403,
            'rewrite' => 400, 'tamper' => 400, 'my books' => 400, 'stale' => 409, 'unconfirmed' => 409,
            'remote conflict' => 409, 'name taken' => 409, 'reserved' => 400, 'existing root' => 200, 'long book' => 400] as $case => $status) {
            yield $case => [$case, $status];
        }
    }

    private function controller(EventRepository $events, string $owner, ?HiddenCoordinateRepository $hidden = null): BookshelfCollectionController
    {
        $user = new User();
        $user->setNpub(PublicKey::fromHex($owner)->toBech32());
        $storage = new TokenStorage();
        $storage->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_USER']));
        $csrf = $this->createMock(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturnCallback(static fn (CsrfToken $token): bool =>
            $token->getId() === 'bookshelf_shelves' && $token->getValue() === 'valid');
        $router = $this->createMock(RouterInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $route, array $params): string =>
            $route === 'bookshelf_shelf_view' ? '/bookshelf/shelves/' . $params['eventId'] . '?name=' . rawurlencode($params['name']) : '');
        $container = new Container();
        $container->set('security.token_storage', $storage);
        $container->set('security.csrf.token_manager', $csrf);
        $container->set('router', $router);
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $controller = new BookshelfCollectionController($events, $this->makeHighlightPreviewAccess($security, hidden: $hidden));
        $controller->setContainer($container);

        return $controller;
    }

    private function directory(array $tags, string $owner = self::AUTHOR): Event
    {
        $event = new Event();
        $event->setId(hash('sha256', serialize($tags)));
        $event->setKind(30045);
        $event->setPubkey($owner);
        $event->setCreatedAt(100);
        $event->setTags($tags);

        return $event;
    }
}
