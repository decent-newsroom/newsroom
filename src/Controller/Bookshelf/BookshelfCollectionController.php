<?php

declare(strict_types=1);

namespace App\Controller\Bookshelf;

use App\Bookshelf\BookshelfCollection;
use App\Bookshelf\BookshelfEventPublisher;
use App\Bookshelf\BookshelfRemoteRevision;
use App\Entity\Event;
use App\Entity\User;
use App\Enum\KindsEnum;
use App\Repository\EventRepository;
use App\Service\EventWorkspace\EventPreviewAccessPolicy;
use App\Service\EventWorkspace\InventoryPolicyException;
use App\Service\GenericEventProjector;
use App\Service\Nostr\NostrEventVerifier;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class BookshelfCollectionController extends AbstractController
{
    public function __construct(
        private readonly EventRepository $events,
        private readonly EventPreviewAccessPolicy $access,
    ) {}

    #[Route('/api/bookshelf/shelves', name: 'bookshelf_shelves', methods: ['GET'])]
    public function shelves(): JsonResponse
    {
        $pubkey = $this->pubkey();
        $shelves = [];
        try {
            $muted = $this->access->inventoryMuteSet($pubkey);
            $batch = [];
            foreach ($this->events->iterateReadingNookEvents($pubkey, [KindsEnum::DIRECTORY->value], false) as $event) {
                $batch[] = $event;
                if (count($batch) === EventPreviewAccessPolicy::INVENTORY_BATCH_SIZE) {
                    array_push($shelves, ...$this->readableShelves($batch, $muted));
                    $batch = [];
                }
            }
            array_push($shelves, ...$this->readableShelves($batch, $muted));
        } catch (InventoryPolicyException) {
            return $this->error('inventory_unavailable', 503);
        }

        return new JsonResponse(['pubkey' => $pubkey, 'shelves' => $shelves], headers: ['Cache-Control' => 'private, no-store']);
    }

    /**
     * @param list<Event> $batch
     * @param array<string, true> $muted
     * @return list<array{id: string, identifier: string, title: string, created_at: int, tags: array<array-key, mixed>}>
     */
    private function readableShelves(array $batch, array $muted): array
    {
        $shelves = [];
        foreach ($this->access->readableInventoryEvents($batch, $muted) as $event) {
            $identifier = BookshelfCollection::identifier($event);
            if ($identifier !== null) {
                $shelves[] = [
                    'id' => $event->getId(),
                    'identifier' => $identifier,
                    'title' => BookshelfCollection::title($event),
                    'created_at' => $event->getCreatedAt(),
                    'tags' => $event->getTags(),
                ];
            }
        }

        return $shelves;
    }

    #[Route('/api/bookshelf/shelves', name: 'bookshelf_shelf_publish', methods: ['POST'])]
    public function publish(
        Request $request,
        NostrEventVerifier $verifier,
        Connection $connection,
        GenericEventProjector $projector,
        BookshelfEventPublisher $publisher,
        LoggerInterface $logger,
        BookshelfRemoteRevision $remoteRevision,
    ): JsonResponse {
        $pubkey = $this->pubkey();
        if (!$this->isCsrfTokenValid('bookshelf_shelves', $request->headers->get('X-CSRF-TOKEN'))) {
            return $this->error('invalid_csrf', 403);
        }
        try {
            $payload = $request->toArray();
        } catch (JsonException) {
            return $this->error('invalid_json', 400);
        }
        $signed = $payload['event'] ?? null;
        $previousId = $payload['previousId'] ?? null;
        if (!is_array($signed) || ($signed['kind'] ?? null) !== KindsEnum::DIRECTORY->value
            || ($signed['content'] ?? null) !== '' || !is_array($signed['tags'] ?? null)
            || !is_int($signed['created_at'] ?? null) || $signed['created_at'] > time() + 300
            || ($previousId !== null && (!is_string($previousId) || preg_match('/^[0-9a-f]{64}$/D', $previousId) !== 1))) {
            return $this->error('invalid_event', 400);
        }
        if (($signed['pubkey'] ?? null) !== $pubkey) {
            return $this->error('wrong_owner', 403);
        }
        $identifier = BookshelfCollection::identifierFromTags($signed['tags']);
        if ($identifier === null) {
            return $this->error('invalid_shelf', 400);
        }
        if ($previousId === null && BookshelfCollection::isReservedForCreation($identifier)) {
            return $this->error('reserved_name', 400);
        }
        try {
            $event = $verifier->fromArray($signed);
            if (!$verifier->verify($event) || $event->getTags()->toArray() !== $signed['tags']) {
                return $this->error('invalid_signature', 400);
            }
        } catch (\Throwable) {
            return $this->error('invalid_event', 400);
        }

        // Relay I/O must finish before taking the database lock.
        if ($remoteRevision->syncNewer($pubkey, $identifier, $previousId)) {
            return $this->error('shelf_conflict', 409);
        }

        $raw = (object) $event->toArray();
        try {
            $connection->transactional(function () use ($connection, $projector, $raw, $identifier, $previousId): void {
                // Serialize local writers even on creation, when no row exists to lock.
                if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                    $connection->executeQuery('SELECT pg_advisory_xact_lock(hashtext(:shelf))', [
                        'shelf' => $raw->kind . ':' . $raw->pubkey . ':' . $identifier,
                    ]);
                }
                $current = $this->events->findLatestBySignedCoordinate($raw->kind, $raw->pubkey, $identifier);
                if ($previousId === null && $current !== null && !BookshelfCollection::isShelf($current)
                    && $this->access->isReadable($current)) {
                    throw new \DomainException('name_taken');
                }
                if ($current?->getId() !== $previousId || ($current !== null && (
                    $raw->created_at <= $current->getCreatedAt() || !BookshelfCollection::isShelf($current)
                    || !$this->access->isReadable($current)
                ))) {
                    throw new \DomainException('shelf_conflict');
                }
                if (!BookshelfCollection::allowsChange($current, $raw->tags)) {
                    throw new \DomainException('invalid_change');
                }
                if (!$this->access->canFetchAddress($raw->kind, $raw->pubkey, $identifier)) {
                    throw new \DomainException('shelf_conflict');
                }

                $projector->projectEventFromNostrEvent($raw, 'local');
                // A tombstone or a newer relay event can prevent local projection.
                if ($this->events->findLatestBySignedCoordinate($raw->kind, $raw->pubkey, $identifier)?->getId() !== $raw->id) {
                    throw new \DomainException('shelf_conflict');
                }
            });
        } catch (\DomainException $exception) {
            return match ($exception->getMessage()) {
                'invalid_change' => $this->error('invalid_change', 400),
                'name_taken' => $this->error('name_taken', 409),
                default => $this->error('shelf_conflict', 409),
            };
        }

        // Avoid holding the database lock during relay I/O.
        try {
            $successes = $publisher->publishToRelays($event);
        } catch (\Throwable $exception) {
            $logger->warning('Bookshelf saved locally but relay publishing failed.', ['exception' => $exception]);
            $successes = 0;
        }

        return new JsonResponse([
            'success' => true,
            'event_id' => $raw->id,
            'relays_success' => $successes,
            'url' => $this->generateUrl('bookshelf_shelf_view', ['eventId' => $raw->id, 'name' => $identifier]),
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    private function pubkey(): string
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return PublicKey::fromBech32($user->getUserIdentifier())?->toHex()
            ?? throw $this->createAccessDeniedException();
    }

    private function error(string $code, int $status): JsonResponse
    {
        return new JsonResponse(['error' => $code], $status, ['Cache-Control' => 'private, no-store']);
    }
}
