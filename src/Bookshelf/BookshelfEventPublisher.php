<?php

declare(strict_types=1);

namespace App\Bookshelf;

use App\Service\GenericEventProjector;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\RelayPublishResult;
use App\Service\Nostr\UserRelayListService;
use DecentNewsroom\BookshelfBundle\Contract\DirectoryEventPublisherInterface;
use Innis\Nostr\Core\Domain\Entity\Event as NostrEvent;

final class BookshelfEventPublisher implements DirectoryEventPublisherInterface
{
    public function __construct(
        private readonly GenericEventProjector $eventProjector,
        private readonly UserRelayListService $userRelayListService,
        private readonly NostrClient $nostrClient,
    ) {
    }

    public function publish(object $rawEvent, string $pubkeyHex): int
    {
        $this->eventProjector->projectEventFromNostrEvent($rawEvent, 'local');

        return $this->publishToRelays(NostrEvent::fromArray((array) $rawEvent));
    }

    public function publishToRelays(NostrEvent $event): int
    {
        $relays = $this->userRelayListService->getRelaysForPublishing($event->getPubkey()->toHex());
        $relayResults = $this->nostrClient->publishEvent($event, $relays, 10);

        $successCount = 0;
        foreach ($relayResults as $result) {
            if (RelayPublishResult::isSuccessful($result)) {
                $successCount++;
            }
        }

        return $successCount;
    }
}
