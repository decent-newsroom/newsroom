<?php

declare(strict_types=1);

namespace App\Controller\Reader;

use App\Enum\RelayPurpose;
use App\Message\StartRelayFeedMessage;
use App\Service\Nostr\RelayFeedBufferService;
use App\Service\Nostr\RelayRegistry;
use App\Service\UserMuteListService;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;

use App\Util\RelayUrlNormalizer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Relay Feed — browse the live article stream from any Nostr relay.
 *
 * Flow:
 *   1. User visits /relay-feed and enters a relay URL (wss://...).
 *   2. POST /relay-feed triggers a StartRelayFeedMessage dispatched to the
 *      async_low_priority worker queue.
 *   3. The handler opens a WebSocket, subscribes to kind:30023 events, and
 *      - publishes each raw card to the Mercure topic /relay-feed/{key}
 *      - buffers up to 100 cards in Redis so late-joining viewers get history
 *   4. GET /relay-feed/{key} renders the buffered cards and opens an EventSource
 *      for live updates via the Stimulus relay-feed controller.
 *   5. Status reads and page views never renew the active flag. Only an explicit,
 *      authenticated Start/Resume POST grants another bounded subscription window.
 */
class RelayFeedController extends AbstractController
{
    #[Route('/relay-feed', name: 'relay_feed_index', methods: ['GET'])]
    public function index(RelayRegistry $relays): Response
    {
        return $this->render('relay_feed/index.html.twig', [
            'allowed_relays' => $this->allowedRelays($relays),
            'recipients'     => $this->recipients(),
        ]);
    }


    /**
     * Start a relay feed subscription.
     * Validates the URL against the configured allowlist, makes a stable key,
     * dispatches the async message, and redirects.
     */
    #[Route('/relay-feed', name: 'relay_feed_start', methods: ['POST'])]
    public function start(
        Request $request,
        RelayFeedBufferService $buffer,
        MessageBusInterface $bus,
        RelayRegistry $relays,
    ): Response {
        if ($this->getUser() === null) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->isCsrfTokenValid('relay_feed_start', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $relayUrl    = trim($request->request->getString('relay_url'));
        $allowed     = $this->allowedRelays($relays);
        $normalized  = RelayUrlNormalizer::normalize($relayUrl);

        $isAllowed = false;
        foreach ($allowed as $allowedUrl) {
            if (RelayUrlNormalizer::normalize($allowedUrl) === $normalized) {
                $isAllowed = true;
                break;
            }
        }

        if (!$isAllowed) {
            return $this->render('relay_feed/index.html.twig', [
                'error'          => 'relay_feed.error_not_allowed',
                'relay_url'      => $relayUrl,
                'allowed_relays' => $allowed,
                'recipients'     => $this->recipients(),
            ]);
        }

        $key = $buffer->makeKey($normalized);

        // Persist the URL and mark as active before dispatching, so the handler
        // immediately finds both when it starts.
        $buffer->storeRelayUrl($key, $normalized);
        $buffer->markActive($key);

        $bus->dispatch(new StartRelayFeedMessage($normalized, $key));

        return $this->redirectToRoute('relay_feed_show', ['key' => $key]);
    }

    /**
     * Show the live relay feed page — renders buffered cards and subscribes to Mercure.
     */
    #[Route('/relay-feed/{key}', name: 'relay_feed_show', requirements: ['key' => '[a-f0-9]{16}'], methods: ['GET'])]
    public function show(
        string $key,
        RelayFeedBufferService $buffer,
        // UserMuteListService $muteListService,
    ): Response {
        $relayUrl = $buffer->getRelayUrl($key);

        if ($relayUrl === null) {
            throw new NotFoundHttpException('Feed not found or expired. Please start a new feed.');
        }

        // ── Resolve user-level mute list (kind 10000, NIP-51) ──
//        $mutedPubkeys = [];
//        $user = $this->getUser();
//        if ($user !== null) {
//            try {
//                $pubkeyHex    = (static function (string $npub): string { $npub = strtolower(trim($npub)); if (str_starts_with($npub, 'nostr:')) { $npub = substr($npub, 6); } return PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub'); })((string) ($user->getUserIdentifier()));
//                $mutedPubkeys = $muteListService->getMutedPubkeys($pubkeyHex);
//            } catch (\Throwable) {
//                // Non-critical — proceed without user mutes
//            }
//        }

        // Filter buffered articles server-side so muted authors are hidden on page load.
        $articles = array_values(array_filter(
            $buffer->getBuffer($key),
            static fn (array $article): bool => !empty($article['d_tag']),
        ));
//        if ($mutedPubkeys !== []) {
//            $mutedSet = array_flip($mutedPubkeys);
//            $articles = array_values(
//                array_filter($articles, fn(array $a) => !isset($mutedSet[$a['pubkey'] ?? '']))
//            );
//        }

        return $this->render('relay_feed/feed.html.twig', [
            'relay_url'      => $relayUrl,
            'relay_key'      => $key,
            'articles'       => $articles,
            'mercure_topic'  => '/relay-feed/' . $key,
            'feed_active'    => $buffer->isActive($key),
            'muted_pubkeys'  => [] // $mutedPubkeys,
        ]);
    }

    /**
     * Read-only status, including for older clients still posting keepalives.
     * Never extends or resurrects a relay subscription.
     */
    #[Route('/relay-feed/{key}/keepalive', name: 'relay_feed_keepalive', requirements: ['key' => '[a-f0-9]{16}'], methods: ['GET', 'POST'])]
    public function keepalive(
        string $key,
        RelayFeedBufferService $buffer,
    ): JsonResponse {
        $relayUrl = $buffer->getRelayUrl($key);

        if ($relayUrl === null) {
            return new JsonResponse(['ok' => false, 'active' => false, 'error' => 'Feed expired'], 404, ['Cache-Control' => 'no-store']);
        }

        return new JsonResponse(['ok' => true, 'active' => $buffer->isActive($key)], 200, ['Cache-Control' => 'no-store']);
    }

    /** @return string[] */
    private function recipients(): array
    {
        return [
            (static function (string $npub): string { $npub = strtolower(trim($npub)); if (str_starts_with($npub, 'nostr:')) { $npub = substr($npub, 6); } return PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub'); })((string) ('npub1ez09adke4vy8udk3y2skwst8q5chjgqzym9lpq4u58zf96zcl7kqyry2lz')),
            (static function (string $npub): string { $npub = strtolower(trim($npub)); if (str_starts_with($npub, 'nostr:')) { $npub = substr($npub, 6); } return PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub'); })((string) ('npub1636uujeewag8zv8593lcvdrwlymgqre6uax4anuq3y5qehqey05sl8qpl4')),
        ];
    }

    /**
     * Relays available for feed subscriptions: project relay (public URL) + content relays.
     * LOCAL is intentionally excluded — it is the internal Docker hostname, not user-facing.
     *
     * @return string[]
     */
    private function allowedRelays(RelayRegistry $relays): array
    {
        return array_unique(array_merge(
            $relays->getForPurpose(RelayPurpose::PROJECT),
            $relays->getForPurpose(RelayPurpose::CONTENT),
        ));
    }
}
