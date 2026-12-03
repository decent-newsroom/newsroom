<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Enum\KindsEnum;
use App\Service\BrowserEventEnrichment;
use App\Service\DispatchThrottle;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class EventEnrichmentController
{
    public const SUPPORTED_KINDS = [
        KindsEnum::METADATA->value,
        KindsEnum::TEXT_NOTE->value,
        KindsEnum::FOLLOWS->value,
        KindsEnum::REPOST->value,
        KindsEnum::REACTION->value,
        KindsEnum::GENERIC_REPOST->value,
        KindsEnum::IMAGE->value,
        KindsEnum::VIDEO->value,
        KindsEnum::SHORT_VIDEO->value,
        KindsEnum::CHANNEL_CREATE->value,
        KindsEnum::CHANNEL_METADATA->value,
        KindsEnum::CHANNEL_MESSAGE->value,
        KindsEnum::CHANNEL_HIDE_MESSAGE->value,
        KindsEnum::CHANNEL_MUTE_USER->value,
        KindsEnum::SPELL->value,
        KindsEnum::FILE_METADATA->value,
        KindsEnum::COMMENTS->value,
        KindsEnum::TABULAR_DATA->value,
        KindsEnum::REPORT->value,
        KindsEnum::LABEL->value,
        KindsEnum::ZAP_REQUEST->value,
        KindsEnum::ZAP_RECEIPT->value,
        KindsEnum::HIGHLIGHTS->value,
        KindsEnum::MUTE_LIST->value,
        KindsEnum::PIN_LIST->value,
        KindsEnum::RELAY_LIST->value,
        KindsEnum::BOOKMARKS->value,
        KindsEnum::INTERESTS->value,
        KindsEnum::MEDIA_FOLLOWS->value,
        KindsEnum::BLOSSOM_SERVER_LIST->value,
        KindsEnum::PAYMENT_TARGETS->value,
        KindsEnum::RELAY_MONITOR_ANNOUNCEMENT->value,
        KindsEnum::BOOKMARK_SETS->value,
        KindsEnum::CURATION_SET->value,
        KindsEnum::CURATION_VIDEOS->value,
        KindsEnum::CURATION_PICTURES->value,
        KindsEnum::INTEREST_SETS->value,
        KindsEnum::LONGFORM->value,
        KindsEnum::PUBLICATION_INDEX->value,
        KindsEnum::PUBLICATION_CONTENT->value,
        KindsEnum::DRIVE->value,
        KindsEnum::DIRECTORY->value,
        KindsEnum::RELAY_DISCOVERY->value,
        KindsEnum::CUSTOM_NIP->value,
        KindsEnum::WIKI->value,
        KindsEnum::FEED_EXPRESSION->value,
        KindsEnum::PLAYLIST->value,
        KindsEnum::ADDRESSABLE_VIDEO->value,
        KindsEnum::ADDRESSABLE_SHORT_VIDEO->value,
        KindsEnum::FOLLOW_PACK->value,
    ];
    public const MAX_BODY_BYTES = 1048576;
    public const MAX_EVENTS = 20;

    public function __construct(
        private readonly BrowserEventEnrichment $enrichment,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly DispatchThrottle $throttle,
    ) {
    }

    #[Route('/api/events/enrich', name: 'api_events_enrich', methods: ['POST'])]
    public function enrich(Request $request): JsonResponse
    {
        $token = $request->headers->get('X-CSRF-TOKEN');
        if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken('browser_event_enrichment', $token))) {
            return new JsonResponse(['error' => 'Invalid CSRF token'], 403);
        }

        if (!$this->throttle->acquire('browser_event_enrichment', hash('sha256', $request->getClientIp() ?? 'unknown'), 1)) {
            return new JsonResponse(['error' => 'Rate limit exceeded'], 429, ['Retry-After' => '1']);
        }

        $length = $request->headers->get('Content-Length');
        if ($length !== null && ctype_digit($length) && (float) $length > self::MAX_BODY_BYTES) {
            return new JsonResponse(['error' => 'Request too large'], 413);
        }
        $content = stream_get_contents($request->getContent(true), self::MAX_BODY_BYTES + 1);
        if ($content === false || strlen($content) > self::MAX_BODY_BYTES) {
            return new JsonResponse(['error' => 'Request too large'], 413);
        }
        try {
            $data = json_decode($content, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new JsonResponse(['error' => 'Invalid JSON'], 400);
        }
        if (!$data instanceof \stdClass || !isset($data->events) || !is_array($data->events)
            || $data->events === []) {
            return new JsonResponse(['error' => 'Invalid events batch'], 400);
        }
        if (count($data->events) > self::MAX_EVENTS) {
            return new JsonResponse(['error' => 'Too many events'], 413);
        }

        $results = [];
        foreach ($data->events as $event) {
            $results[] = $this->enrichment->enrich($event instanceof \stdClass ? get_object_vars($event) : $event);
        }

        return new JsonResponse(['results' => $results]);
    }
}
