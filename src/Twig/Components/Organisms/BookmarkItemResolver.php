<?php

namespace App\Twig\Components\Organisms;

use App\Entity\Event;
use App\Repository\EventRepository;
use App\Service\Reader\HighlightPage;
use Psr\Log\LoggerInterface;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
/**
 * Resolves a single bookmarked item (event ref, coordinate, pubkey, or tag)
 * and renders the appropriate preview card.
 */
#[AsTwigComponent('Organisms:BookmarkItemResolver')]
final class BookmarkItemResolver
{
    public string $type = '';   // e, a, p, t
    public string $value = '';  // event id, coordinate, pubkey hex, or tag string
    public ?string $relay = null;
    /** Resolved Event entity for 'e'-type items */
    public ?Event $event = null;
    /** Error message when resolution fails */
    public ?string $error = null;
    public function __construct(
        private readonly EventRepository $eventRepository,
        private readonly LoggerInterface $logger,
        private readonly ?HighlightPage $highlights = null,
    ) {}
    public function mount(?string $type = null, ?string $value = null, ?string $relay = null, ?Event $resolvedEvent = null): void
    {
        // Twig invokes mount before assigning remaining public props.
        $this->type = $type ?? $this->type;
        $this->value = $value ?? $this->value;
        $this->relay = $relay ?? $this->relay;
        if ($this->type === 'e' && $this->value) {
            // Server-side batch result, never a LiveProp or an authorization grant.
            if ($resolvedEvent !== null) {
                if (strtolower($resolvedEvent->getId()) !== strtolower($this->value)) {
                    $this->error = 'Failed to load event';
                    return;
                }
                $this->event = $resolvedEvent;
                return;
            }
            try {
                $this->event = $this->eventRepository->findById($this->value);
                if ($this->event === null && $this->highlights !== null) {
                    $projection = $this->highlights->findProjection($this->value);
                    if ($projection !== null && $this->highlights->isInteractive($projection)) {
                        $this->event = $projection;
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->warning('BookmarkItemResolver: failed to load event from DB', [
                    'eventId' => $this->value,
                    'error' => $e->getMessage(),
                ]);
                $this->error = 'Failed to load event';
            }
        }
    }
}
