<?php

declare(strict_types=1);

namespace App\Service\EventWorkspace;

use App\Dto\EventWorkspace\EventPresentation;
use App\Dto\EventWorkspace\EventReference;
use App\Dto\EventWorkspace\EventReferenceRole;
use App\Dto\EventWorkspace\EventReferenceStatus;
use App\Dto\EventWorkspace\EventReferenceType;
use App\Entity\Article;
use App\Enum\KindsEnum;
use App\Repository\ArticleRepository;
use App\Service\Nostr\NostrEventVerifier;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class PublicationTocArticles
{
    public function __construct(
        private ArticleRepository $articles,
        private EventPreviewAccessPolicy $access,
        private AuthoredArticlePreview $presentations,
        private NostrEventVerifier $verifier,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param list<EventReference> $references
     * @return array<int, array{status: string, article: ?Article}>
     */
    public function resolve(array $references): array
    {
        $targets = $positions = [];
        foreach ($references as $reference) {
            if ($reference->role !== EventReferenceRole::Content
                || $reference->type !== EventReferenceType::Address
                || $reference->targetKind !== KindsEnum::LONGFORM->value
                || $reference->status !== EventReferenceStatus::Unresolved
                || $reference->targetPubkey === null || $reference->targetIdentifier === null) {
                continue;
            }
            $key = hash('sha256', ($reference->versionEventId ?? '') . ':' . $reference->target);
            $positions[$reference->position] = $key;
            $targets[$key] = [
                'pubkey' => $reference->targetPubkey,
                'slug' => $reference->targetIdentifier,
                'eventId' => $reference->versionEventId,
            ];
        }

        $candidates = $this->articles->findWorkspaceArticleMetadata($targets);
        $results = [];
        foreach ($targets as $key => $target) {
            $article = $candidates[$key] ?? null;
            if ($article === null) {
                $results[$key] = ['status' => 'missing', 'article' => null];
                continue;
            }
            $readable = ($target['eventId'] === null || $target['eventId'] === $article->getEventId())
                && $this->isReadable($article, $target['pubkey'], $target['slug']);
            $results[$key] = [
                'status' => $readable ? 'available' : 'unavailable',
                'article' => $readable ? $article : null,
            ];
        }

        return array_map(static fn (string $key): array => $results[$key], $positions);
    }

    public function loadBody(EventReference $reference, string $eventId): EventPresentation
    {
        $pubkey = $reference->targetPubkey;
        $slug = $reference->targetIdentifier;
        $metadata = $this->resolve([$reference])[$reference->position]['article'] ?? null;
        if ($pubkey === null || $slug === null || $metadata?->getEventId() !== $eventId) {
            throw new NotFoundHttpException();
        }
        $article = $this->articles->findOneBy([
            'eventId' => $eventId, 'kind' => KindsEnum::LONGFORM,
            'pubkey' => $pubkey, 'slug' => $slug,
        ], ['id' => 'ASC']);
        if (!$article instanceof Article || !$this->isReadable($article, $pubkey, $slug)) {
            throw new NotFoundHttpException();
        }

        try {
            $raw = $article->getRaw();
            if (is_array($raw) && $this->verifier->verify($this->verifier->fromArray($raw))) {
                $presentation = $this->presentations->fromAuthorizedArticle($article, null);
                if ($presentation !== null) {
                    return $presentation;
                }
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Reading Nook article body could not be verified.', [
                'event_id' => $eventId, 'exception' => $exception,
            ]);
        }

        throw new NotFoundHttpException();
    }

    private function isReadable(Article $article, string $pubkey, string $slug): bool
    {
        $tags = $article->getRaw()['tags'] ?? null;

        return is_array($tags)
            && !EventWorkspaceScopePolicy::isScoped($tags)
            && !EventPresentation::hasSensitiveTagEvidence($tags)
            && $this->access->isArticleReadable($article, $pubkey, $slug);
    }
}
