<?php

declare(strict_types=1);

namespace App\Service\EventWorkspace;

use App\Bookshelf\BookshelfIndex;
use App\Dto\EventWorkspace\EventReference;
use App\Dto\EventWorkspace\EventReferenceStatus;
use App\Dto\EventWorkspace\EventReferenceType;
use App\Dto\EventWorkspace\EventWorkspaceIdentity;
use App\Dto\EventWorkspace\EventWorkspaceIdentityType;
use App\Dto\EventWorkspace\EventWorkspaceResolutionResult;
use App\Entity\Event;
use App\Entity\User;
use App\Repository\DeletedEventRepository;
use App\Repository\EventRepository;
use App\Repository\HiddenCoordinateRepository;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\UserMuteListService;
use App\Service\EventWorkspace\Metrics\WorkspaceMetrics;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use Symfony\Bundle\SecurityBundle\Security;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Exception\MercuryApiException;

/**
 * One DB-only page of target previews, not a general graph traversal.
 * The caller authorizes the source. Every target is independently filtered.
 */
final readonly class TargetPreviewResolver
{
    public function __construct(
        private EventRepository $events,
        private DeletedEventRepository $deletions,
        private HiddenCoordinateRepository $hiddenCoordinates,
        private ContentAuthorAccessPolicy $authors,
        private EventPresentationFactory $presentations,
        private Security $security,
        private UserMuteListService $mutes,
        private ?WorkspaceMetrics $metrics = null,
        private ?BookshelfIndex $booksIndex = null,
    ) {}

    /**
     * Non-event references and invalid raw identities retain their source row
     * but have no fabricated target identity. Keys are source tag positions.
     *
     * @param list<EventReference> $references At most 50 visible occurrences
     * @param list<int> $invalidPinPositions
     * @return array<int, EventWorkspaceResolutionResult>
     */
    public function resolvePage(array $references, array $invalidPinPositions = [], bool $includeBooksIndex = false): array
    {
        return $this->observeResolution(fn (): array => $this->resolveForKinds($references, $invalidPinPositions, [], false, $includeBooksIndex));
    }

    /**
     * Resolve only local, empty-content NKBIP-04 directories. Keeping this
     * allowlist separate prevents generic previews from widening directory
     * access to arbitrary event kinds.
     *
     * @param list<EventReference> $references
     * @param list<int> $invalidPinPositions
     * @return array<int, EventWorkspaceResolutionResult>
     */
    public function resolveDirectoryPage(array $references, array $invalidPinPositions = []): array
    {
        return $this->observeResolution(fn (): array => $this->resolveForKinds($references, $invalidPinPositions, [30045], true));
    }

    /**
     * @param callable(): array<int, EventWorkspaceResolutionResult> $resolve
     * @return array<int, EventWorkspaceResolutionResult>
     */
    private function observeResolution(callable $resolve): array
    {
        try {
            $results = $resolve();
        } catch (\Throwable $error) {
            $this->metrics?->resolution('failed');
            throw $error;
        }
        foreach ($results as $result) {
            $this->metrics?->resolution($result->status->value);
        }

        return $results;
    }

    /**
     * @param list<EventReference> $references
     * @param list<int> $invalidPinPositions
     * @param list<int> $allowedKinds
     * @return array<int, EventWorkspaceResolutionResult>
     */
    private function resolveForKinds(
        array $references,
        array $invalidPinPositions,
        array $allowedKinds,
        bool $directoriesOnly,
        bool $includeBooksIndex = false,
    ): array
    {
        if (count($references) > 50) {
            throw new \InvalidArgumentException('Target previews are limited to one page.');
        }
        $requests = [];
        $results = [];
        $coordinates = [];
        $ids = [];
        foreach ($references as $reference) {
            if ($reference->target === null) {
                continue;
            }
            $identity = match ($reference->type) {
                EventReferenceType::EventId => EventWorkspaceIdentity::eventId($reference->target),
                EventReferenceType::Address => EventWorkspaceIdentity::address($reference->target, $reference->versionEventId),
                default => null,
            };
            if ($identity === null) {
                continue;
            }
            if (in_array($reference->position, $invalidPinPositions, true)) {
                $results[$reference->position] = EventWorkspaceResolutionResult::invalid($identity);
                continue;
            }
            if ($reference->status !== EventReferenceStatus::Unresolved) {
                continue;
            }
            if ($directoriesOnly && $identity->type === EventWorkspaceIdentityType::Address
                && !in_array($reference->targetKind, $allowedKinds, true)) {
                $results[$reference->position] = EventWorkspaceResolutionResult::restricted($identity);
                continue;
            }
            $requests[$reference->position] = $identity;
            if ($identity->type === EventWorkspaceIdentityType::Address && $identity->versionEventId === null) {
                $coordinates[] = $identity->value;
            } else {
                $ids[] = $identity->versionEventId ?? $identity->value;
            }
        }
        if ($requests === []) {
            return $results;
        }

        $user = $this->security->getUser();
        $reader = $user instanceof User ? PublicKey::fromBech32($user->getUserIdentifier())?->toHex() : null;
        if ($reader === null) {
            foreach ($requests as $position => $identity) {
                $results[$position] = EventWorkspaceResolutionResult::restricted($identity);
            }

            return $results;
        }
        // Strict lookup propagates failures rather than silently dropping mutes.
        $muted = array_fill_keys(array_map('strtolower', $this->mutes->getMutedPubkeysStrict($reader)), true);
        $targets = $directoriesOnly
            ? $this->events->findWorkspaceDirectoryTargets(
                array_values(array_unique($coordinates)), array_values(array_unique($ids)),
            )
            : $this->events->findWorkspacePreviewTargets(
                array_values(array_unique($coordinates)), array_values(array_unique($ids)),
            );
        $booksIndexFailed = false;
        if ($includeBooksIndex && $this->booksIndex !== null) {
            $targets = $this->includeIndexedBooks($targets, $coordinates, $ids, $booksIndexFailed);
        }
        $byId = $targets['eventIds'];
        foreach ($targets['coordinates'] as $event) {
            $byId[strtolower($event->getId())] = $event;
        }
        $events = array_values($byId);
        $suppressedIds = array_fill_keys($this->deletions->findSuppressedEventIds($events), true);
        $suppressedAuthors = array_fill_keys($this->authors->suppressedPubkeys(array_map(
            static fn (Event $event): string => $event->getPubkey(), $events,
        )), true);
        $metadata = [];
        $targetCoordinates = [];
        foreach ($events as $event) {
            // Apply moderation and reader filters before constructing metadata.
            if (($directoriesOnly && !in_array($event->getKind(), $allowedKinds, true))
                || isset($suppressedIds[strtolower($event->getId())])
                || isset($suppressedAuthors[strtolower($event->getPubkey())])
                || isset($muted[strtolower($event->getPubkey())])
                || ($directoriesOnly
                    && $event->getKind() === 30045
                    && !$this->hasStringDTag($event))) {
                continue;
            }
            $preview = $this->presentations->fromAuthorizedTargetMetadata($event);
            if ($directoriesOnly && $preview->isSensitive) {
                continue;
            }
            $metadata[strtolower($event->getId())] = $preview;
            if ($preview->coordinate !== null) {
                $targetCoordinates[] = $preview->coordinate;
            }
        }
        $hidden = array_fill_keys($this->hiddenCoordinates->findHiddenCoordinates($targetCoordinates), true);
        foreach ($requests as $position => $identity) {
            $event = $identity->type === EventWorkspaceIdentityType::Address && $identity->versionEventId === null
                ? ($targets['coordinates'][$identity->value] ?? null)
                : ($targets['eventIds'][$identity->versionEventId ?? $identity->value] ?? null);
            if ($event === null) {
                $isBookLookup = $identity->type === EventWorkspaceIdentityType::EventId
                    || str_starts_with($identity->value, '30040:');
                $results[$position] = $booksIndexFailed && $isBookLookup
                    ? EventWorkspaceResolutionResult::failed($identity)
                    : EventWorkspaceResolutionResult::missing($identity);
                continue;
            }
            $preview = $metadata[strtolower($event->getId())] ?? null;
            if ($preview === null || ($preview->coordinate !== null && isset($hidden[$preview->coordinate]))) {
                $results[$position] = EventWorkspaceResolutionResult::restricted($identity);
                continue;
            }
            if ($identity->type === EventWorkspaceIdentityType::Address && $preview->coordinate !== $identity->value) {
                $results[$position] = EventWorkspaceResolutionResult::unavailable($identity);
                continue;
            }
            $results[$position] = EventWorkspaceResolutionResult::available($identity, $preview);
        }

        return $results;
    }

    /** @param array{coordinates: array<string, Event>, eventIds: array<string, Event>} $targets
     *  @param list<string> $coordinates
     *  @param list<string> $ids
     *  @return array{coordinates: array<string, Event>, eventIds: array<string, Event>}
     */
    private function includeIndexedBooks(array $targets, array $coordinates, array $ids, bool &$failed): array
    {
        $requested = [];
        foreach (array_unique($coordinates) as $coordinate) {
            $parts = explode(':', $coordinate, 3);
            if (count($parts) === 3 && $parts[0] === '30040') {
                $requested[$coordinate] = ['pubkey' => $parts[1], 'identifier' => $parts[2]];
            }
        }
        $books = [];
        try {
            if ($ids !== []) {
                $books = $this->booksIndex->getPublicationEventsByIds(array_values(array_unique($ids)));
            }
        } catch (MercuryApiException) {
            $failed = true;
        }
        try {
            if ($requested !== []) {
                array_push($books, ...$this->booksIndex->getPublicationRevisions(array_values($requested)));
            }
        } catch (MercuryApiException) {
            $failed = true;
        }

        foreach ($books as $book) {
            if ($book->kind !== 30040) {
                continue;
            }
            $event = new Event();
            $event->setId(strtolower($book->id));
            $event->setKind($book->kind);
            $event->setPubkey(strtolower($book->pubkey));
            $event->setCreatedAt($book->createdAt);
            $event->setTags($book->tags);
            if (in_array($event->getId(), $ids, true)) {
                $targets['eventIds'][$event->getId()] ??= $event;
            }
            foreach ($book->tags as $tag) {
                if (($tag[0] ?? null) !== 'd') {
                    continue;
                }
                if (is_string($tag[1] ?? null)) {
                    $coordinate = '30040:' . $event->getPubkey() . ':' . $tag[1];
                    $local = $targets['coordinates'][$coordinate] ?? null;
                    if (isset($requested[$coordinate]) && ($local === null
                        || $event->getCreatedAt() > $local->getCreatedAt()
                        || ($event->getCreatedAt() === $local->getCreatedAt() && strcmp($event->getId(), $local->getId()) < 0))) {
                        $targets['coordinates'][$coordinate] = $event;
                    }
                }
                break;
            }
        }

        return $targets;
    }

    /**
     * Directory targets use the first raw d tag as their replaceable identity.
     * An explicit empty string is valid; absent and malformed values are not.
     */
    private function hasStringDTag(Event $event): bool
    {
        /** @var array<array-key, mixed> $tags */
        $tags = $event->getTags();
        foreach ($tags as $tag) {
            if (!is_array($tag) || ($tag[0] ?? null) !== 'd') {
                continue;
            }

            return is_string($tag[1] ?? null);
        }

        return false;
    }
}
