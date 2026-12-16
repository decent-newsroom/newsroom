<?php

declare(strict_types=1);

namespace App\Service\Reader;

use App\Dto\EventWorkspace\EventPresentation;
use App\Entity\Event;
use App\Enum\KindsEnum;
use App\Repository\HighlightRepository;
use App\Service\EventWorkspace\EventPreviewAccessPolicy;
use App\Service\EventWorkspace\EventWorkspaceScopePolicy;
use App\Service\Nostr\NostrEventVerifier;

final readonly class HighlightPage
{
    public function __construct(
        private HighlightRepository $highlights,
        private NostrEventVerifier $verifier,
        private EventPreviewAccessPolicy $access,
        private HighlightSourceVisibility $sources,
    ) {}

    public function findProjection(string $id): ?Event
    {
        $raw = $this->highlights->findOneBy(['eventId' => $id])?->getRawEvent();
        if ($raw === null || ($raw['id'] ?? null) !== $id || ($raw['kind'] ?? null) !== KindsEnum::HIGHLIGHTS->value
            || !is_string($raw['pubkey'] ?? null) || !is_int($raw['created_at'] ?? null)
            || !is_array($raw['tags'] ?? null) || !is_string($raw['content'] ?? null) || !is_string($raw['sig'] ?? null)) {
            return null;
        }

        try {
            if (!$this->verifier->verify($this->verifier->fromArray($raw))) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        $event = new Event();
        $event->setId($id);
        $event->setKind($raw['kind']);
        $event->setPubkey($raw['pubkey']);
        $event->setCreatedAt($raw['created_at']);
        $event->setTags($raw['tags']);
        $event->setContent($raw['content']);
        $event->setSig($raw['sig']);

        return $event;
    }

    public function canRead(Event $event): bool
    {
        return $event->getKind() === KindsEnum::HIGHLIGHTS->value
            && preg_match('/^[0-9a-f]{64}$/D', $event->getPubkey()) === 1
            && !EventWorkspaceScopePolicy::isScopedInteraction($event->getTags())
            && $this->access->isReadable($event);
    }

    public function isInteractive(Event $event): bool
    {
        return $this->canRead($event)
            && !EventPresentation::hasSensitiveTagEvidence($event->getTags())
            && $this->sources->readableEventSource($event->getTags()) !== null;
    }
}
