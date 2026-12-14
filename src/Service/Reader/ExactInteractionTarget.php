<?php

declare(strict_types=1);

namespace App\Service\Reader;

use App\Dto\EventWorkspace\EventPresentation;
use App\Entity\Event;
use App\Enum\KindsEnum;
use App\Repository\EventRepository;
use App\Service\EventWorkspace\EventPreviewAccessPolicy;
use App\Service\EventWorkspace\EventWorkspaceScopePolicy;

final readonly class ExactInteractionTarget
{
    public function __construct(
        private EventRepository $events,
        private HighlightPage $highlights,
        private EventPreviewAccessPolicy $access,
    ) {}

    public function find(string $id): ?Event
    {
        $event = $this->events->findById($id) ?? $this->highlights->findProjection($id);
        if ($event === null || $event->getId() !== $id) {
            return null;
        }
        if ($event->getKind() === KindsEnum::HIGHLIGHTS->value) {
            return $this->highlights->isInteractive($event) ? $event : null;
        }

        return self::isMediaKind($event->getKind()) && self::canReadMedia($event, $this->access)
            && self::allowsMediaActions($event) ? $event : null;
    }

    public static function isMediaKind(int $kind): bool
    {
        return in_array($kind, [20, 21, 22, 34235, 34236], true);
    }

    /** A local media/highlight revision cannot be published through the article coordinate path. */
    public function requiresExactLookup(string $eventId): bool
    {
        $kind = ($this->events->findById($eventId) ?? $this->highlights->findProjection($eventId))?->getKind();

        return $kind !== null && ($kind === KindsEnum::HIGHLIGHTS->value || self::isMediaKind($kind));
    }

    public static function canReadMedia(Event $event, EventPreviewAccessPolicy $access): bool
    {
        return preg_match('/^[0-9a-f]{64}$/D', $event->getId()) === 1
            && preg_match('/^[0-9a-f]{64}$/D', $event->getPubkey()) === 1
            && !EventWorkspaceScopePolicy::isScoped($event->getTags())
            && $access->isReadable($event);
    }

    public static function allowsMediaActions(Event $event): bool
    {
        return !EventPresentation::hasSensitiveTagEvidence($event->getTags())
            && !in_array('-', array_column($event->getTags(), 0), true);
    }

    public static function videoCoordinate(Event $event): ?string
    {
        if (!in_array($event->getKind(), [34235, 34236], true) || $event->getSignedIdentifier() === null) {
            return null;
        }

        return $event->getKind() . ':' . $event->getPubkey() . ':' . $event->getSignedIdentifier();
    }
}
