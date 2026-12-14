<?php

declare(strict_types=1);

namespace App\Service;

use App\Controller\Api\EventEnrichmentController;
use App\Enum\KindsEnum;
use App\Exception\BannedAuthorEvent;
use App\Repository\DeletedEventRepository;
use App\Repository\EventRepository;
use App\Service\Graph\EventIngestionListener;
use App\Service\Nostr\AuthorIngestionGate;
use App\Service\Nostr\NostrEventIngressGuard;
use App\Service\Nostr\NostrEventVerifier;
use Psr\Log\LoggerInterface;

class BrowserEventEnrichment
{
    public function __construct(
        private readonly NostrEventIngressGuard $guard,
        private readonly NostrEventVerifier $verifier,
        private readonly AuthorIngestionGate $authors,
        private readonly DeletedEventRepository $deletions,
        private readonly EventRepository $events,
        private readonly GenericEventProjector $projector,
        private readonly EventIngestionListener $graph,
        private readonly BrowserArticleProjector $articles,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return array{id: ?string, status: string, graph?: string, article?: string} */
    public function enrich(mixed $raw): array
    {
        $id = is_array($raw) && is_string($raw['id'] ?? null) ? $raw['id'] : null;
        if (!$this->hasSignedEnvelope($raw)) {
            return ['id' => $id, 'status' => 'invalid'];
        }
        if (!in_array($raw['kind'], EventEnrichmentController::SUPPORTED_KINDS, true)) {
            return ['id' => $id, 'status' => 'unsupported'];
        }

        try {
            $this->guard->normalizeArray($raw);
            if (!$this->verifier->verify($this->verifier->fromArray($raw))) {
                return ['id' => $id, 'status' => 'invalid'];
            }
        } catch (\Throwable) {
            return ['id' => $id, 'status' => 'invalid'];
        }

        try {
            $this->authors->assertAllowed($raw['pubkey']);
            $dTag = null;
            foreach ($raw['tags'] as $tag) {
                // Only trusted relay ingestion can distinguish protected
                // Essayist articles from other protected longform events.
                if ($raw['kind'] === KindsEnum::LONGFORM->value && $tag[0] === '-') {
                    return ['id' => $id, 'status' => 'unsupported'];
                }
                if ($dTag === null && $tag[0] === 'd') {
                    $dTag = $tag[1] ?? '';
                }
            }
            if ($this->deletions->isSuppressed($id, $raw['kind'], $raw['pubkey'], $dTag, $raw['created_at'])) {
                return ['id' => $id, 'status' => 'suppressed'];
            }
            $alreadyStored = $this->events->find($id) !== null;
            $this->projector->projectEventFromNostrEvent((object) $raw, 'browser-enrichment');
            // The projector can return a tombstone stub or a newer replacement.
            $stored = $this->events->find($id);
            if ($stored === null) {
                return ['id' => $id, 'status' => 'not_stored'];
            }
        } catch (BannedAuthorEvent) {
            return ['id' => $id, 'status' => 'suppressed'];
        } catch (\Throwable $e) {
            $this->logger->error('Browser event enrichment could not store event', ['event_id' => $id, 'exception' => $e]);
            return ['id' => $id, 'status' => 'failed'];
        }

        $result = ['id' => $id, 'status' => $alreadyStored ? 'duplicate' : 'saved'];
        if ($alreadyStored) {
            try {
                $this->graph->processEvent($stored);
                $result['graph'] = 'processed';
            } catch (\Throwable $e) {
                $this->logger->warning('Browser event enrichment graph projection failed', ['event_id' => $id, 'exception' => $e]);
                $result['graph'] = 'failed';
            }
        }
        if ($raw['kind'] === KindsEnum::LONGFORM->value) {
            try {
                $this->articles->project((object) $raw);
                $result['article'] = 'processed';
            } catch (\Throwable $e) {
                $this->logger->warning('Browser event enrichment article projection failed', ['event_id' => $id, 'exception' => $e]);
                $result['article'] = 'failed';
            }
        }
        return $result;
    }

    private function hasSignedEnvelope(mixed $raw): bool
    {
        if (!is_array($raw)
            || !is_string($raw['id'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $raw['id']) !== 1
            || !is_string($raw['pubkey'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $raw['pubkey']) !== 1
            || !is_string($raw['sig'] ?? null) || preg_match('/^[0-9a-f]{128}$/D', $raw['sig']) !== 1
            || !is_int($raw['kind'] ?? null) || !is_int($raw['created_at'] ?? null) || $raw['created_at'] < 0
            || !is_string($raw['content'] ?? null) || !is_array($raw['tags'] ?? null) || !array_is_list($raw['tags'])) {
            return false;
        }
        foreach ($raw['tags'] as $tag) {
            if (!is_array($tag) || !array_is_list($tag) || $tag === []) {
                return false;
            }
            foreach ($tag as $element) {
                if (!is_string($element)) {
                    return false;
                }
            }
        }
        return true;
    }
}
