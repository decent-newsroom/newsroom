<?php

declare(strict_types=1);

namespace App\Bookshelf;

use App\Dto\EventWorkspace\EventReference;
use App\Dto\EventWorkspace\EventReferenceRole;
use App\Dto\EventWorkspace\EventReferenceStatus;
use App\Dto\EventWorkspace\EventReferenceType;
use App\Service\EventWorkspace\PublicationTocArticles;
use App\Util\CommonMark\Converter;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Resolves signed article occurrences using the same policy as publication previews. */
final readonly class BookshelfReaderArticles
{
    public function __construct(
        private PublicationTocArticles $articles,
        private Converter $converter,
        private LoggerInterface $logger,
    ) {}

    /** @param list<array<string, mixed>> $refs @return array<string, array<string, mixed>> */
    public function resolve(array $refs): array
    {
        $references = [];
        foreach ($refs as $ref) {
            if ($ref['kind'] !== 30023 || $ref['invalid']) {
                continue;
            }
            $references[$ref['key']] = new EventReference(
                '', $ref['position'], 'a', EventReferenceType::Address,
                $ref['coordinate'], $ref['coordinate'], 30023, $ref['pubkey'], $ref['identifier'],
                EventReferenceRole::Content, EventReferenceStatus::Unresolved, $ref['relay'], $ref['pin'],
            );
        }

        $result = [];
        foreach (array_chunk($references, 50, true) as $chunk) {
            $resolved = $this->articles->resolve(array_values($chunk));
            foreach ($chunk as $key => $reference) {
                $article = $resolved[$reference->position]['article'] ?? null;
                if ($article === null || $article->getEventId() === null) {
                    continue;
                }
                try {
                    $presentation = $this->articles->loadBody($reference, $article->getEventId());
                } catch (NotFoundHttpException) {
                    continue;
                }
                $content = $presentation->textContent ?? '';
                try {
                    $html = $this->converter->withLocalRendering(fn (): string => $this->converter->convertToHTML($content, 'markdown', 30023));
                } catch (\Throwable $exception) {
                    $this->logger->warning('Bookshelf article conversion failed.', ['event_id' => $presentation->eventId, 'exception' => $exception]);
                    $html = '<pre>' . htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
                }
                $result[$key] = ['id' => $presentation->eventId, 'title' => $presentation->title,
                    'summary' => $presentation->description, 'content' => $content, 'html' => $html];
            }
        }
        return $result;
    }
}
