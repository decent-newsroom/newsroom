<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Enum\KindsEnum;
use App\Message\PublishReactionMessage;
use App\Service\GenericEventProjector;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\UserRelayListService;
use App\Service\Reader\ExactInteractionTarget;
use Innis\Nostr\Core\Domain\Entity\Event;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/reactions')]
final class ReactionController extends AbstractController
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly NostrEventVerifier $eventVerifier,
    ) {
    }

    #[Route('/current', name: 'api_reactions_current', methods: ['GET'])]
    public function current(Request $request, EntityManagerInterface $em, ?ExactInteractionTarget $targets = null): JsonResponse
    {
        $eventId = $request->query->get('eventId');
        if ($eventId !== null) {
            if (!is_string($eventId) || !preg_match('/^[0-9a-f]{64}$/D', $eventId) || $targets?->find($eventId) === null) {
                return new JsonResponse(['error' => 'Event not available'], 404, ['Cache-Control' => 'private, no-store']);
            }

            $identifier = $this->getUser()?->getUserIdentifier();
            $pubkey = is_string($identifier) && str_starts_with($identifier, 'npub1')
                ? PublicKey::fromBech32($identifier)?->toHex()
                : null;
            $likes = $this->exactEventState($eventId, KindsEnum::REACTION, $em, $pubkey);
            $reposts = $this->exactEventState($eventId, KindsEnum::GENERIC_REPOST, $em, $pubkey);
            $response = new JsonResponse([
                'count' => $likes['count'],
                'liked' => $likes['active'],
                'repostCount' => $reposts['count'],
                'reposted' => $reposts['active'],
            ]);
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        }

        $coordinate = trim((string) $request->query->get('coordinate', ''));
        if (!$this->isValidCoordinate($coordinate)) {
            return new JsonResponse(['error' => 'Invalid coordinate'], 400);
        }

        $params = $this->buildCoordinateTagParams($coordinate);
        $refCondition = '(e.tags @> CAST(:aTag AS jsonb) OR e.tags @> CAST(:upperATag AS jsonb))';
        $likeParams = ['likeContent' => '+', 'emptyLikeContent' => ''];

        $conn = $em->getConnection();
        $count = (int) $conn->executeQuery(
            "SELECT COUNT(DISTINCT e.pubkey)
             FROM event e
             WHERE e.kind = :kind
               AND e.content IN (:likeContent, :emptyLikeContent)
               AND {$refCondition}",
            ['kind' => KindsEnum::REACTION->value] + $likeParams + $params,
        )->fetchOne();

        $liked = false;
        $user = $this->getUser();
        if ($user !== null) {
            try {
                $pubkey = (static function (string $npub): string { $npub = strtolower(trim($npub)); if (str_starts_with($npub, 'nostr:')) { $npub = substr($npub, 6); } return PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub'); })((string) ($user->getUserIdentifier()));
                $liked = (bool) $conn->executeQuery(
                    "SELECT 1
                     FROM event e
                     WHERE e.kind = :kind
                       AND e.content IN (:likeContent, :emptyLikeContent)
                       AND e.pubkey = :pubkey
                       AND {$refCondition}
                     LIMIT 1",
                    ['kind' => KindsEnum::REACTION->value, 'pubkey' => $pubkey] + $likeParams + $params,
                )->fetchOne();
            } catch (\Throwable) {
                $liked = false;
            }
        }

        return new JsonResponse([
            'liked' => $liked,
            'count' => $count,
        ]);
    }

    #[Route('/publish', name: 'api_reactions_publish', methods: ['POST'])]
    public function publish(
        Request $request,
        UserRelayListService $userRelayListService,
        GenericEventProjector $eventProjector,
        MessageBusInterface $messageBus,
        EntityManagerInterface $em,
        ?ExactInteractionTarget $targets = null,
    ): JsonResponse {
        try {
            $data = json_decode($request->getContent(), true);
            if (!is_array($data) || !isset($data['event']) || !is_array($data['event'])) {
                return new JsonResponse(['error' => 'Invalid request data'], 400);
            }

            $signedEvent = $data['event'];
            foreach (['id', 'pubkey', 'created_at', 'kind', 'tags', 'content', 'sig'] as $field) {
                if (!array_key_exists($field, $signedEvent)) {
                    return new JsonResponse(['error' => 'Missing required event fields'], 400);
                }
            }
            if (!is_array($signedEvent['tags'])) {
                return new JsonResponse(['error' => 'Invalid reaction tags'], 400);
            }

            $kind = KindsEnum::tryFrom((int) $signedEvent['kind']);
            if (!in_array($kind, [KindsEnum::REACTION, KindsEnum::GENERIC_REPOST], true)) {
                return new JsonResponse(['error' => 'Invalid reaction event kind'], 400);
            }

            if ($kind === KindsEnum::REACTION && $signedEvent['content'] !== '+') {
                return new JsonResponse(['error' => 'Only positive reactions are supported here'], 400);
            }

            $coordinate = $this->extractCoordinate($signedEvent['tags']);
            $refs = array_values(array_filter($signedEvent['tags'], static fn ($tag): bool =>
                is_array($tag) && in_array($tag[0] ?? null, ['e', 'p', 'k', 'a', 'A', 'E'], true)
            ));
            $tags = array_column($refs, 1, 0);
            $eventId = null;
            if ($coordinate !== null && $this->isValidCoordinate($coordinate)) {
                if ($kind !== KindsEnum::REACTION) {
                    return new JsonResponse(['error' => 'Invalid article reaction'], 400);
                }
                // NIP-25 clients may sign both an article revision (e) and its address (a).
                // Media and highlight revision checks cannot be bypassed by attaching an article address.
                if (isset($tags['e'])) {
                    $declaredKind = (int) ($tags['k'] ?? 0);
                    if (!is_string($tags['e']) || !preg_match('/^[0-9a-f]{64}$/D', $tags['e'])
                        || $declaredKind === KindsEnum::HIGHLIGHTS->value || ExactInteractionTarget::isMediaKind($declaredKind)
                        || $targets?->requiresExactLookup($tags['e'])) {
                        return new JsonResponse(['error' => 'Invalid article reaction target'], 400);
                    }
                }
                $targetAuthor = explode(':', $coordinate, 3)[1];
            } else {
                // Require a single target of each type. These are signed Nostr
                // references, not author or target values from the page request.
                $eventId = $tags['e'] ?? null;
                if (count($refs) !== ($coordinate === null ? 3 : 4) || count($tags) !== count($refs)
                    || !isset($tags['p'], $tags['k']) || isset($tags['A']) || isset($tags['E'])
                    || !is_string($eventId) || !preg_match('/^[0-9a-f]{64}$/D', $eventId)) {
                    return new JsonResponse(['error' => 'Invalid event reference'], 400);
                }
                $target = $targets?->find($eventId);
                if ($target === null || $tags['p'] !== $target->getPubkey() || $tags['k'] !== (string) $target->getKind()) {
                    return new JsonResponse(['error' => 'Event not available'], 404);
                }
                if ($coordinate !== null && (($tags['a'] ?? null) !== $coordinate || $coordinate !== ExactInteractionTarget::videoCoordinate($target))) {
                    return new JsonResponse(['error' => 'Coordinate does not match the event'], 400);
                }
                $targetAuthor = $target->getPubkey();
                if ($kind === KindsEnum::GENERIC_REPOST && $signedEvent['content'] !== '') {
                    return new JsonResponse(['error' => 'Repost must use an exact event reference'], 400);
                }
            }

            $eventObj = $this->eventVerifier->fromArray($signedEvent);

            if (!$this->eventVerifier->verify($eventObj)) {
                return new JsonResponse(['error' => 'Event signature verification failed'], 400);
            }

            $rawEventArray = [
                'id' => (string) $signedEvent['id'],
                'pubkey' => (string) $signedEvent['pubkey'],
                'created_at' => (int) $signedEvent['created_at'],
                'kind' => (int) $signedEvent['kind'],
                'tags' => $signedEvent['tags'],
                'content' => (string) $signedEvent['content'],
                'sig' => (string) $signedEvent['sig'],
            ];
            $rawEvent = (object) $rawEventArray;
            $eventProjector->projectEventFromNostrEvent($rawEvent, 'local');

            $relays = $this->collectRelaysForPublishing(
                (string) $signedEvent['pubkey'],
                $targetAuthor,
                $userRelayListService,
            );

            // Relay publishing is blocking network I/O and, done inline for many
            // relays, can exceed PHP's max execution time and trigger an
            // uncatchable fatal (bypassing this try/catch and surfacing as a
            // generic 500). The reaction is already persisted and counted
            // locally above, so hand the relay fan-out to an async worker.
            $messageBus->dispatch(new PublishReactionMessage($rawEventArray, $relays));

            $this->logger->info('Queued signed interaction for relay broadcast', [
                'event_id' => $signedEvent['id'],
                'coordinate' => $coordinate,
                'target_event_id' => $eventId,
                'relay_count' => count($relays),
            ]);

            return new JsonResponse([
                'status' => 'ok',
                'event_id' => $signedEvent['id'],
                'count' => $eventId === null
                    ? $this->countLikes($coordinate, $em)
                    : $this->exactEventState($eventId, $kind, $em)['count'],
                'relays' => [
                    'total' => count($relays),
                    'queued' => true,
                ],
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Error publishing signed interaction', [
                'error' => $e->getMessage(),
            ]);

            return new JsonResponse([
                'error' => 'Failed to publish reaction: ' . $e->getMessage(),
            ], 500);
        }
    }

    /** @return array{count: int, active: bool} */
    private function exactEventState(string $eventId, KindsEnum $kind, EntityManagerInterface $em, ?string $pubkey = null): array
    {
        $positive = $kind === KindsEnum::REACTION ? "AND content IN ('+', '')" : '';
        $result = $em->getConnection()->executeQuery(
            "SELECT COUNT(DISTINCT pubkey) AS total, MAX(CASE WHEN pubkey = :pubkey THEN 1 ELSE 0 END) AS active
             FROM event WHERE kind = :kind AND tags @> CAST(:tag AS jsonb) {$positive}
               AND (SELECT tag->>1 FROM jsonb_array_elements(tags) WITH ORDINALITY AS ref(tag, position)
                    WHERE tag->>0 = 'e' ORDER BY position DESC LIMIT 1) = :eventId",
            [
                'pubkey' => $pubkey,
                'kind' => $kind->value,
                'tag' => json_encode([['e', $eventId]], JSON_THROW_ON_ERROR),
                'eventId' => $eventId,
            ],
        )->fetchAssociative();

        return ['count' => (int) $result['total'], 'active' => (bool) $result['active']];
    }

    /**
     * @param array<int, mixed> $tags
     */
    private function extractCoordinate(array $tags): ?string
    {
        foreach ($tags as $tag) {
            if (!is_array($tag) || count($tag) < 2) {
                continue;
            }
            if (($tag[0] === 'a' || $tag[0] === 'A') && is_string($tag[1])) {
                return $tag[1];
            }
        }

        return null;
    }

    private function isValidCoordinate(string $coordinate): bool
    {
        $parts = explode(':', $coordinate, 3);

        return count($parts) === 3
            && ctype_digit($parts[0])
            && !ExactInteractionTarget::isMediaKind((int) $parts[0])
            && preg_match('/^[0-9a-f]{64}$/', $parts[1]) === 1
            && $parts[2] !== '';
    }

    /**
     * @return array{aTag:string, upperATag:string}
     */
    private function buildCoordinateTagParams(string $coordinate): array
    {
        return [
            'aTag' => json_encode([['a', $coordinate]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'upperATag' => json_encode([['A', $coordinate]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
    }

    private function countLikes(string $coordinate, EntityManagerInterface $em): int
    {
        $params = $this->buildCoordinateTagParams($coordinate);
        $conn = $em->getConnection();

        return (int) $conn->executeQuery(
            "SELECT COUNT(DISTINCT e.pubkey)
             FROM event e
             WHERE e.kind = :kind
               AND e.content IN (:likeContent, :emptyLikeContent)
               AND (e.tags @> CAST(:aTag AS jsonb) OR e.tags @> CAST(:upperATag AS jsonb))",
            ['kind' => KindsEnum::REACTION->value, 'likeContent' => '+', 'emptyLikeContent' => ''] + $params,
        )->fetchOne();
    }

    /**
     * @return string[]
     */
    private function collectRelaysForPublishing(
        string $reactorPubkey,
        string $articleAuthorPubkey,
        UserRelayListService $userRelayListService,
    ): array {
        $relays = [];

        foreach ([$reactorPubkey, $articleAuthorPubkey] as $pubkey) {
            try {
                foreach ($userRelayListService->getRelaysForPublishing($pubkey) as $relay) {
                    if (!in_array($relay, $relays, true)) {
                        $relays[] = $relay;
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Failed to get relays for reaction publish', [
                    'pubkey' => substr($pubkey, 0, 8) . '...',
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($relays === []) {
            $relays = $userRelayListService->getFallbackRelays();
        }

        return array_values(array_unique($relays));
    }
}
