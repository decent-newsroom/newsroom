<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Event;
use App\Enum\KindsEnum;
use App\Repository\EventRepository;
use App\Repository\HiddenCoordinateRepository;
use App\Service\EventWorkspace\EventPreviewAccessPolicy;
use App\Service\EventWorkspace\EventWorkspaceScopePolicy;
use App\Service\Nostr\NostrKeyService;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\UserMuteListService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api')]
class ChapterFetchController extends AbstractController
{
    public function __construct(
        private readonly EventRepository $events,
        private readonly ContentAuthorAccessPolicy $authors,
        private readonly EventPreviewAccessPolicy $access,
        private readonly HiddenCoordinateRepository $hidden,
        private readonly UserMuteListService $mutes,
        private readonly NostrKeyService $keys,
        private readonly LoggerInterface $logger,
    ) {}

    #[Route('/fetch-chapter', name: 'api_fetch_chapter', methods: ['POST'])]
    public function fetchChapter(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if ($user === null) {
            return new JsonResponse(['error' => 'Authentication required'], 401);
        }
        if (!$this->isCsrfTokenValid('fetch_chapter', $request->headers->get('X-CSRF-Token'))) {
            return new JsonResponse(['error' => 'Invalid CSRF token'], 403);
        }
        if (strlen($request->getContent()) > 8192) {
            return new JsonResponse(['error' => 'Request too large'], 413);
        }
        $data = json_decode($request->getContent(), true);
        $parsed = $this->parseCoordinate(is_array($data) ? ($data['coordinate'] ?? null) : null);
        if ($parsed === null) {
            return new JsonResponse(['error' => 'Invalid chapter coordinate'], 400);
        }
        [$pubkey, $identifier, $coordinate] = $parsed;
        if (!$this->canRequest($pubkey, $coordinate, $user->getUserIdentifier())) {
            return new JsonResponse(['error' => 'Not found'], 404);
        }
        $local = $this->events->findByNaddr(KindsEnum::PUBLICATION_CONTENT->value, $pubkey, $identifier);
        if ($local instanceof Event) {
            return $this->matches($local, $pubkey, $identifier)
                && !EventWorkspaceScopePolicy::isScoped($local->getTags())
                && $this->access->isReadable($local)
                ? new JsonResponse(['queued' => false, 'status' => 'ready'])
                : new JsonResponse(['error' => 'Not found'], 404);
        }

        // Fetching an unknown target needs an authorized signed source and a
        // worker that rechecks target scope before ingestion. This endpoint
        // lacks that contract; do not enqueue unrestricted relay work.
        return new JsonResponse(['queued' => false, 'error' => 'Fetch unavailable'], 403);
    }

    #[Route('/fetch-chapter/status', name: 'api_fetch_chapter_status', methods: ['GET'])]
    public function status(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if ($user === null) {
            return new JsonResponse(['error' => 'Authentication required'], 401);
        }
        $parsed = $this->parseCoordinate($request->query->get('coordinate'));
        if ($parsed === null) {
            return new JsonResponse(['error' => 'Invalid chapter coordinate'], 400);
        }
        [$pubkey, $identifier, $coordinate] = $parsed;
        if (!$this->canRequest($pubkey, $coordinate, $user->getUserIdentifier())) {
            return new JsonResponse(['error' => 'Not found'], 404);
        }
        $local = $this->events->findByNaddr(KindsEnum::PUBLICATION_CONTENT->value, $pubkey, $identifier);
        if ($local instanceof Event) {
            return $this->matches($local, $pubkey, $identifier)
                && !EventWorkspaceScopePolicy::isScoped($local->getTags())
                && $this->access->isReadable($local)
                ? new JsonResponse(['status' => 'ready'])
                : new JsonResponse(['error' => 'Not found'], 404);
        }
        return new JsonResponse(['status' => 'missing']);
    }

    /** @return array{string, string, string}|null */
    private function parseCoordinate(mixed $coordinate): ?array
    {
        if (!is_string($coordinate) || strlen($coordinate) > 1024) {
            return null;
        }
        $parts = explode(':', $coordinate, 3);
        if (count($parts) !== 3 || $parts[0] !== '30041'
            || preg_match('/^[a-f0-9]{64}$/iD', $parts[1]) !== 1
            || strlen($parts[2]) > 512) {
            return null;
        }
        $pubkey = strtolower($parts[1]);
        return [$pubkey, $parts[2], '30041:' . $pubkey . ':' . $parts[2]];
    }

    private function canRequest(string $pubkey, string $coordinate, string $viewer): bool
    {
        try {
            $this->authors->assertReadable($pubkey);
            return !$this->hidden->isHidden($coordinate)
                && !in_array($pubkey, array_map('strtolower', $this->mutes->getMutedPubkeysStrict($this->keys->convertToHex($viewer))), true);
        } catch (NotFoundHttpException) {
            return false;
        } catch (\Throwable $exception) {
            $this->logger->error('Chapter fetch access check failed; denying request.', [
                'exception' => $exception,
            ]);
            return false;
        }
    }

    private function matches(Event $event, string $pubkey, string $identifier): bool
    {
        if ($event->getKind() !== KindsEnum::PUBLICATION_CONTENT->value || strtolower($event->getPubkey()) !== $pubkey) {
            return false;
        }
        foreach ($event->getTags() as $tag) {
            if (is_array($tag) && ($tag[0] ?? null) === 'd') {
                return ($tag[1] ?? null) === $identifier;
            }
        }
        return false;
    }

}
