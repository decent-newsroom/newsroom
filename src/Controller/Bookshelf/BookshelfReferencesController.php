<?php

declare(strict_types=1);

namespace App\Controller\Bookshelf;

use App\Entity\Event;
use App\Entity\User;
use App\Enum\KindsEnum;
use App\Repository\DeletedEventRepository;
use App\Repository\EventRepository;
use App\Repository\HiddenCoordinateRepository;
use App\Service\EventWorkspace\BookshelfReferencePage;
use App\Service\Reader\ContentAuthorAccessPolicy;
use DecentNewsroom\BookshelfBundle\Service\Bookshelf\BookshelfDirectoryService;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Psr\Log\LoggerInterface;

final class BookshelfReferencesController extends AbstractController
{
    public function __construct(
        #[Autowire('%event_workspace_expansion_enabled%')]
        private readonly bool $expansionEnabled = true,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    #[Route('/bookshelf/my-books/references', name: 'bookshelf_directory_references', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function references(
        Request $request,
        EventRepository $events,
        BookshelfReferencePage $pages,
        DeletedEventRepository $deletions,
        ContentAuthorAccessPolicy $authorAccess,
        HiddenCoordinateRepository $hiddenCoordinates,
    ): Response {
        if (!$this->expansionEnabled) {
            throw $this->createNotFoundException();
        }
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $query = $request->query->all();
        $rawPage = $query['page'] ?? '1';
        $eventId = $query['eventId'] ?? null;
        $page = is_scalar($rawPage) ? filter_var($rawPage, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]) : false;
        if ($page === false
            || ($eventId !== null && (!is_string($eventId) || preg_match('/^[0-9a-f]{64}$/', $eventId) !== 1))
            || ($page > 1 && $eventId === null)) {
            throw new BadRequestHttpException('Invalid directory page.');
        }

        $pubkey = PublicKey::fromBech32($user->getUserIdentifier())?->toHex()
            ?? throw $this->createAccessDeniedException();
        $identifier = BookshelfDirectoryService::IDENTIFIER;
        try {
            $authorAccess->assertReadable($pubkey);
            if ($hiddenCoordinates->isHidden('30045:' . $pubkey . ':' . $identifier)) {
                throw $this->createNotFoundException();
            }
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            return $this->lookupFailed($exception);
        }

        $criteria = ['pubkey' => $pubkey, 'kind' => KindsEnum::DIRECTORY->value, 'dTag' => $identifier];
        if ($eventId !== null) {
            $criteria['id'] = $eventId;
        }
        try {
            $event = $events->findOneBy($criteria, ['created_at' => 'DESC', 'id' => 'ASC']);
        } catch (\Throwable $exception) {
            return $this->lookupFailed($exception);
        }
        if ($event === null && $eventId !== null) {
            throw $this->createNotFoundException();
        }
        if ($event instanceof Event) {
            $signedIdentifier = null;
            foreach ($event->getTags() as $tag) {
                if (($tag[0] ?? null) === 'd') {
                    $signedIdentifier = $tag[1] ?? null;
                    break;
                }
            }
            try {
                $suppressed = $deletions->isSuppressed(
                    $event->getId(), $event->getKind(), $event->getPubkey(), $identifier, $event->getCreatedAt(),
                );
            } catch (\Throwable $exception) {
                return $this->lookupFailed($exception);
            }
            if ($signedIdentifier !== $identifier || $suppressed) {
                throw $this->createNotFoundException();
            }
        }

        try {
            $directoryPage = $event === null ? null : $pages->fromAuthorizedEvent($event, $page);
        } catch (\Throwable $exception) {
            return $this->lookupFailed($exception);
        }
        $response = $this->render('bookshelf/_directory_references.html.twig', ['directoryPage' => $directoryPage]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function lookupFailed(\Throwable $exception): Response
    {
        $this->logger?->error('My Books directory lookup failed.', ['exception' => $exception]);
        $response = $this->render('bookshelf/_directory_references.html.twig', [
            'directoryPage' => null,
            'lookupFailed' => true,
        ], new Response(status: Response::HTTP_SERVICE_UNAVAILABLE));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
