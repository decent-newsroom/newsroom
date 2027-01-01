<?php

declare(strict_types=1);

namespace App\Controller\Bookshelf;

use App\Bookshelf\BookshelfCollection;
use App\Bookshelf\BookshelfDirectoryBooks;
use App\Enum\KindsEnum;
use App\Repository\EventRepository;
use App\Service\EventWorkspace\DriveMountAccess;
use DecentNewsroom\BookshelfBundle\Navigation\BookshelfNavigationTrait;
use DecentNewsroom\BookshelfBundle\Service\Bookshelf\BookshelfDirectoryService;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class MyBooksController extends AbstractController
{
    use BookshelfNavigationTrait;

    #[Route('/bookshelf/my-books', name: 'bookshelf_my_books_local_fallback', methods: ['GET'], priority: 10)]
    #[IsGranted('ROLE_USER')]
    public function index(
        Request $request,
        BookshelfDirectoryService $directoryService,
        BookshelfDirectoryBooks $directoryBooks,
    ): Response {
        $user = $this->getUser();
        \assert($user !== null);

        $pubkey = $this->pubkeyFromIdentifier((string) $user->getUserIdentifier());
        $directoryTags = $directoryService->getEditableTagsForUser($pubkey);

        return $this->render('@Bookshelf/bookshelf/my_books.html.twig', [
            ...$this->bookPage($request, $directoryService, $directoryBooks, $directoryTags),
            'directoryTags' => $directoryTags,
            'directoryIdentifier' => BookshelfDirectoryService::IDENTIFIER,
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/bookshelf/shelves/{eventId}', name: 'bookshelf_shelf_view', requirements: ['eventId' => '[0-9a-f]{64}'], methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function shelf(
        string $eventId,
        Request $request,
        DriveMountAccess $access,
        BookshelfDirectoryService $directoryService,
        BookshelfDirectoryBooks $directoryBooks,
        EventRepository $events,
    ): Response {
        $user = $this->getUser() ?? throw $this->createAccessDeniedException();
        $owner = $this->pubkeyFromIdentifier($user->getUserIdentifier());
        $shelf = $access->readableRoot($eventId, $owner);
        if ($shelf === null) {
            return $this->redirectToCurrentShelf($request->query->all()['name'] ?? null, $owner, $access, $events);
        }
        if (!BookshelfCollection::isShelf($shelf)) {
            throw $this->createNotFoundException();
        }

        return $this->render('bookshelf/shelf.html.twig', [
            ...$this->bookPage($request, $directoryService, $directoryBooks, $shelf->getTags()),
            'eventId' => $eventId,
            'identifier' => BookshelfCollection::identifier($shelf),
            'shelfTitle' => BookshelfCollection::title($shelf),
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    /** Superseded revisions are deleted, so old links fall back to the signed name. */
    private function redirectToCurrentShelf(mixed $name, string $owner, DriveMountAccess $access, EventRepository $events): Response
    {
        // PostgreSQL rejects invalid UTF-8 and NUL bytes in text parameters.
        $latest = is_string($name) && $name !== '' && mb_check_encoding($name, 'UTF-8') && !str_contains($name, "\0")
            ? $events->findLatestBySignedCoordinate(KindsEnum::DIRECTORY->value, $owner, $name)
            : null;
        if ($latest === null || !BookshelfCollection::isShelf($latest)
            || $access->readableRoot($latest->getId(), $owner) === null) {
            throw $this->createNotFoundException();
        }
        $response = $this->redirectToRoute('bookshelf_shelf_view', [
            'eventId' => strtolower($latest->getId()), 'name' => $name,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /** @return array<string, mixed> */
    private function bookPage(
        Request $request,
        BookshelfDirectoryService $directoryService,
        BookshelfDirectoryBooks $directoryBooks,
        array $directoryTags,
    ): array {
        $requestedPage = filter_var($request->query->all()['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($requestedPage === false) {
            throw new BadRequestHttpException('Invalid My Books page.');
        }

        $references = $directoryService->extractBookReferences($directoryTags);
        $pageSize = BookshelfDirectoryBooks::PAGE_SIZE;
        $lastPage = max(1, intdiv(count($references) + $pageSize - 1, $pageSize));
        $page = min($requestedPage, $lastPage);
        $result = $directoryBooks->resolve(array_slice($references, ($page - 1) * $pageSize, $pageSize));

        return [
            'bookshelfNav' => $this->buildBookshelfNav(true),
            'books' => $result['books'],
            'available' => $result['available'],
            'referenceCount' => count($references),
            'missingBookCount' => $result['missing'],
            'missingReferences' => $result['missingReferences'],
            'page' => $page,
            'hasPrevious' => $page > 1,
            'hasNext' => $page < $lastPage,
        ];
    }

    private function pubkeyFromIdentifier(string $npub): string
    {
        $npub = strtolower(trim($npub));
        if (str_starts_with($npub, 'nostr:')) {
            $npub = substr($npub, 6);
        }

        return PublicKey::fromBech32($npub)?->toHex()
            ?? throw new \InvalidArgumentException('Not a valid npub');
    }
}
