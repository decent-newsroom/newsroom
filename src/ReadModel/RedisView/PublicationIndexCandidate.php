<?php

declare(strict_types=1);

namespace App\ReadModel\RedisView;

use App\Dto\EventWorkspace\EventPresentation;
use App\Dto\EventWorkspace\InventoryEventIdentity;
use App\Entity\Event;
use App\Enum\KindsEnum;
use App\Service\EventWorkspace\EventWorkspaceScopePolicy;

/** Display fields for one exact revision. Access is evaluated for each request. */
final readonly class PublicationIndexCandidate implements InventoryEventIdentity
{
    private function __construct(
        public string $pubkey,
        public string $slug,
        public string $indexEventId,
        public int $createdAt,
        public ?string $title,
        public ?string $summary,
        public ?string $image,
        private bool $restricted,
    ) {}

    public static function fromEvent(Event $event): ?self
    {
        $slug = $event->getSignedIdentifier();
        if ($event->getKind() !== KindsEnum::PUBLICATION_INDEX->value || $slug === null
            || preg_match('/^[0-9a-f]{64}$/iD', $event->getId()) !== 1
            || preg_match('/^[0-9a-f]{64}$/iD', $event->getPubkey()) !== 1) {
            return null;
        }
        $pubkey = strtolower($event->getPubkey());
        $id = strtolower($event->getId());
        if (EventWorkspaceScopePolicy::isScopedInventoryList($event->getTags())
            || EventPresentation::hasSensitiveTagEvidence($event->getTags())) {
            // This revision still shadows older cards for the same coordinate.
            return new self($pubkey, $slug, $id, $event->getCreatedAt(), null, null, null, true);
        }
        $fields = ['title' => null, 'summary' => null, 'image' => null];
        foreach ($event->getTags() as $tag) {
            if (is_array($tag) && is_string($tag[0] ?? null) && is_string($tag[1] ?? null)
                && array_key_exists($tag[0], $fields) && $fields[$tag[0]] === null) {
                $fields[$tag[0]] = $tag[1];
            }
        }
        $image = $fields['image'];
        if ($image !== null && (filter_var($image, FILTER_VALIDATE_URL) === false
            || !in_array(strtolower((string) parse_url($image, PHP_URL_SCHEME)), ['http', 'https'], true))) {
            $image = null;
        }

        return new self($pubkey, $slug, $id, $event->getCreatedAt(),
            $fields['title'] ?: ($slug !== '' ? $slug : null), $fields['summary'], $image, false);
    }

    public function getId(): string
    {
        return $this->indexEventId;
    }

    public function getPubkey(): string
    {
        return $this->pubkey;
    }

    public function getKind(): int
    {
        return KindsEnum::PUBLICATION_INDEX->value;
    }

    public function getCreatedAt(): int
    {
        return $this->createdAt;
    }

    public function getSignedIdentifier(): string
    {
        return $this->slug;
    }

    public function isRestricted(): bool
    {
        return $this->restricted;
    }
}
