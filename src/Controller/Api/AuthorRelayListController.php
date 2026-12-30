<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Service\Nostr\UserRelayListService;
use App\Service\Nostr\NostrEventVerifier;
use App\Repository\EventRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final readonly class AuthorRelayListController
{
    #[Route('/api/events/author-relays/{pubkey}', name: 'api_event_author_relays', requirements: ['pubkey' => '[0-9a-f]{64}'], methods: ['GET'])]
    public function __invoke(string $pubkey, UserRelayListService $relayLists, EventRepository $events, NostrEventVerifier $verifier): JsonResponse
    {
        $list = $relayLists->getStoredRelayListForDisplay($pubkey);
        $event = $events->findLatestByPubkeyAndKind($pubkey, 10002);
        if ($event !== null && $event->getCreatedAt() >= ($list['created_at'] ?? 0)) {
            try {
                $valid = $verifier->verify($verifier->fromArray([
                    'id' => $event->getId(), 'pubkey' => $event->getPubkey(), 'kind' => $event->getKind(),
                    'created_at' => $event->getCreatedAt(), 'tags' => $event->getTags(),
                    'content' => $event->getContent(), 'sig' => $event->getSig(),
                ]));
                if ($valid) {
                    $write = [];
                    foreach ($event->getTags() as $tag) {
                        if (is_array($tag) && ($tag[0] ?? null) === 'r' && is_string($tag[1] ?? null)
                            && (!isset($tag[2]) || $tag[2] === 'write')) {
                            $write[] = $tag[1];
                        }
                    }
                    $list = ['write' => array_values(array_unique($write))];
                }
            } catch (\Throwable) {
                // Ignore malformed legacy event rows and keep the parsed local list.
            }
        }

        return new JsonResponse(['relays' => $list === null ? null : $list['write']], headers: ['Cache-Control' => 'private, no-store']);
    }
}
