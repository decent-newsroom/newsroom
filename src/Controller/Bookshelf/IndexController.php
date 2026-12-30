<?php

declare(strict_types=1);

namespace App\Controller\Bookshelf;

use App\Bookshelf\BookContainingIndexes;
use App\Bookshelf\BookshelfIndexSource;
use App\Dto\EventWorkspace\EventPresentation;
use App\Dto\EventWorkspace\EventReferenceRole;
use App\Dto\UserMetadata;
use App\Repository\EventRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\EventWorkspace\EventPresentationFactory;
use App\Service\EventWorkspace\PublicationTocPage;
use App\Service\EventWorkspace\PublicationTocTraversalSigner;
use App\Service\EventWorkspace\PublicationChapterPreview;
use App\Service\Magazine\PublicationIndexClassifier;
use App\Util\CommonMark\Converter;
use DecentNewsroom\BookshelfBundle\Navigation\BookshelfNavigationTrait;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** An explicit Bookshelf viewer; deliberately independent of magazine classification. */
final class IndexController extends AbstractController
{
    use BookshelfNavigationTrait;

    public function __construct(
        private readonly BookshelfIndexSource $sources,
        private readonly EventPresentationFactory $presentations,
        private readonly PublicationTocPage $pages,
        private readonly PublicationTocTraversalSigner $signer,
        private readonly EventRepository $events,
        private readonly RedisCacheService $profileCache,
        #[Autowire('%env(bool:EVENT_WORKSPACE_EXPANSION_ENABLED)%')]
        private readonly bool $expansionEnabled = true,
    ) {}

    #[Route('/bookshelf/index/{eventId}', name: 'bookshelf_index', requirements: ['eventId' => '[a-fA-F0-9]{64}'], methods: ['GET'], priority: 10)]
    public function redirectIndex(string $eventId): Response
    {
        return $this->redirectToRoute('bookshelf_read_native_fallback', ['id' => $eventId], Response::HTTP_MOVED_PERMANENTLY);
    }

    public function show(string $eventId, Request $request, PublicationIndexClassifier $classifier): Response
    {
        $event = $this->sources->read($eventId);
        $pubkey = strtolower($event->getPubkey());
        $metadataEvent = $this->events->findLatestMetadataByPubkey($pubkey);
        $authorMetadata = $metadataEvent === null
            ? $this->profileCache->getMetadata($pubkey, refreshOnMiss: false)
            : UserMetadata::fromMetadataEvent($metadataEvent);
        $presentation = $this->presentations->fromAuthorizedEvent($event);

        return $this->render('bookshelf/index.html.twig', [
            'bookshelfNav' => $this->buildBookshelfNav($this->getUser() !== null),
            'presentation' => $presentation,
            'authorMetadata' => $authorMetadata->toStdClass(),
            'tocHeading' => $this->tocHeading($presentation),
            'tocPageNumber' => $this->pageNumber($request),
            'isBook' => $classifier->isBook($event->getTags()),
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/bookshelf/index/{eventId}/containing-indexes', name: 'bookshelf_index_containing_indexes', requirements: ['eventId' => '[0-9a-f]{64}'], methods: ['GET'])]
    public function containingIndexes(string $eventId, BookContainingIndexes $containingIndexes): Response
    {
        $event = $this->sources->read($eventId);

        return $this->render('bookshelf/_containing_indexes.html.twig', [
            'eventId' => $eventId,
            'containingIndexes' => $containingIndexes->forBook($event),
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/bookshelf/index/{eventId}/contents', name: 'bookshelf_index_contents', requirements: ['eventId' => '[0-9a-f]{64}'], methods: ['GET'], priority: 10)]
    public function contents(string $eventId, Request $request): Response
    {
        $page = $this->pageNumber($request);
        $event = $this->sources->read($eventId);

        return $this->render('reader/reading_nook/_publication_toc.html.twig', [
            'tocPage' => $this->pages->fromAuthorizedEvent(
                $event, $page, routeName: 'bookshelf_index_contents',
                separateFeaturedArticle: true, filterDeletedTargets: false, includeArticles: true,
            ),
            'tocNestedRoute' => 'bookshelf_index_toc',
            'tocBookshelfLinks' => true,
            'tocArticlePreviewEnabled' => $this->expansionEnabled,
            'tocArticlePreviewRoute' => 'bookshelf_index_article_preview',
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/bookshelf/index/{eventId}/toc', name: 'bookshelf_index_toc', requirements: ['eventId' => '[0-9a-f]{64}'], methods: ['GET'], priority: 10)]
    public function toc(string $eventId, Request $request): Response
    {
        if (!$this->expansionEnabled) {
            throw $this->createNotFoundException();
        }
        $page = $this->pageNumber($request);
        $query = $request->query->all();
        $rawPath = $query['path'] ?? null;
        $occurrence = $query['occurrence'] ?? null;
        $coordinate = $query['coordinate'] ?? null;
        $signature = $query['signature'] ?? null;
        if (!is_string($rawPath) || strlen($rawPath) > PublicationTocPage::MAX_EXPANSION_DEPTH * 65
            || !is_string($occurrence) || preg_match('/^[0-9a-f]{64}$/', $occurrence) !== 1
            || !is_string($coordinate) || !is_string($signature)) {
            throw new BadRequestHttpException('Invalid nested TOC path.');
        }
        $path = explode(',', $rawPath);
        if (count($path) >= PublicationTocPage::MAX_EXPANSION_DEPTH
            || count(array_unique($path)) !== count($path)) {
            throw new BadRequestHttpException('Invalid nested TOC path.');
        }
        foreach ($path as $id) {
            if (preg_match('/^[0-9a-f]{64}$/', $id) !== 1) {
                throw new BadRequestHttpException('Invalid nested TOC path.');
            }
        }
        if (!$this->signer->isValid($eventId, $page, $path, $occurrence, $coordinate, $signature)) {
            throw new BadRequestHttpException('Invalid nested TOC signature.');
        }
        // Reauthorize each ancestor using the current public-index access rules.
        foreach ($path as $id) {
            $this->sources->read($id);
        }
        $event = $this->sources->read($eventId);
        if (in_array($eventId, $path, true)
            || $this->presentations->fromAuthorizedEvent($event)->coordinate !== $coordinate) {
            throw $this->createNotFoundException();
        }

        return $this->render('reader/reading_nook/_publication_toc.html.twig', [
            'tocPage' => $this->pages->fromAuthorizedEvent(
                $event, $page, $path, $occurrence, 'bookshelf_index_toc',
                separateFeaturedArticle: true, filterDeletedTargets: false, includeArticles: true,
            ),
            'tocNestedRoute' => 'bookshelf_index_toc',
            'tocBookshelfLinks' => true,
            'tocArticlePreviewEnabled' => true,
            'tocArticlePreviewRoute' => 'bookshelf_index_article_preview',
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/bookshelf/index/{eventId}/toc/{position}/article-preview', name: 'bookshelf_index_article_preview', requirements: ['eventId' => '[0-9a-f]{64}', 'position' => '\d+'], methods: ['GET'])]
    public function articlePreview(
        string $eventId,
        string $position,
        Request $request,
        PublicationChapterPreview $preview,
        Converter $converter,
        LoggerInterface $logger,
    ): Response {
        if (!$this->expansionEnabled) {
            throw $this->createNotFoundException();
        }
        $tagPosition = filter_var($position, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $query = $request->query->all();
        $page = $this->pageNumber($request);
        $rawPath = $query['path'] ?? '';
        $occurrence = $query['occurrence'] ?? null;
        $coordinate = $query['coordinate'] ?? null;
        $signature = $query['signature'] ?? null;
        if ($tagPosition === false || !is_string($rawPath)
            || strlen($rawPath) > PublicationTocPage::MAX_EXPANSION_DEPTH * 65) {
            throw new BadRequestHttpException('Invalid article preview path.');
        }
        $path = $rawPath === '' ? [] : explode(',', $rawPath);
        if (count($path) >= PublicationTocPage::MAX_EXPANSION_DEPTH
            || count(array_unique($path)) !== count($path)
            || in_array($eventId, $path, true)) {
            throw new BadRequestHttpException('Invalid article preview path.');
        }
        foreach ($path as $id) {
            if (preg_match('/^[0-9a-f]{64}$/D', $id) !== 1) {
                throw new BadRequestHttpException('Invalid article preview path.');
            }
        }
        if ($path === []) {
            if ($occurrence !== null || $coordinate !== null || $signature !== null) {
                throw new BadRequestHttpException('Unexpected nested TOC state.');
            }
        } elseif (!is_string($occurrence) || preg_match('/^[0-9a-f]{64}$/D', $occurrence) !== 1
            || !is_string($coordinate) || !is_string($signature)
            || !$this->signer->isValid($eventId, $page, $path, $occurrence, $coordinate, $signature)) {
            throw new BadRequestHttpException('Invalid nested TOC signature.');
        }

        $target = $query['target'] ?? null;
        $targetOccurrence = $query['targetOccurrence'] ?? null;
        $targetCoordinate = $query['targetCoordinate'] ?? null;
        $targetSignature = $query['targetSignature'] ?? null;
        if (!is_string($target) || preg_match('/^[0-9a-f]{64}$/D', $target) !== 1
            || !is_string($targetOccurrence) || preg_match('/^[0-9a-f]{64}$/D', $targetOccurrence) !== 1
            || !is_string($targetCoordinate) || !str_starts_with($targetCoordinate, '30023:')
            || !is_string($targetSignature)
            || !hash_equals(hash('sha256', ($occurrence ?? 'root:' . $eventId) . ':chapter:' . $tagPosition . ':' . $target), $targetOccurrence)
            || !$this->signer->isValid($target, 1, [...$path, $eventId], $targetOccurrence, $targetCoordinate, $targetSignature)) {
            throw new BadRequestHttpException('Invalid article preview identity.');
        }

        foreach ($path as $id) {
            $this->sources->read($id);
        }
        $source = $this->sources->read($eventId);
        if ($path !== [] && $this->presentations->fromAuthorizedEvent($source)->coordinate !== $coordinate) {
            throw $this->createNotFoundException();
        }
        $chapter = $preview->fromAuthorizedIndexOccurrence($source, $tagPosition, $target, $targetCoordinate, []);
        $contentHtml = null;
        try {
            $contentHtml = $converter->withLocalRendering(fn (): string => $this->profileCache->withLocalMetadataOnly(
                fn (): string => $converter->convertToHTML($chapter['content'], format: 'markdown', renderMedia: false),
            ));
        } catch (\Throwable $exception) {
            $logger->warning('Bookshelf article preview conversion failed.', [
                'event_id' => $chapter['eventId'], 'exception' => $exception,
            ]);
        }

        return $this->render('reader/reading_nook/_publication_chapter_preview.html.twig', [
            'chapter' => $chapter,
            'contentHtml' => $contentHtml,
            'articlePreview' => true,
            'frameId' => 'nook-chapter-' . ($occurrence ?? $eventId) . '-' . $tagPosition,
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    private function pageNumber(Request $request): int
    {
        $page = filter_var($request->query->get('page', '1'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($page === false) {
            throw new BadRequestHttpException('Invalid page.');
        }

        return $page;
    }

    private function tocHeading(EventPresentation $presentation): string
    {
        $leafKinds = [];
        $articleCount = 0;
        $hasIndex = false;
        $onlyArticlesAndIndexes = true;
        foreach ($presentation->references as $reference) {
            if ($reference->role !== EventReferenceRole::Content) {
                continue;
            }
            $articleCount += $reference->targetKind === 30023 ? 1 : 0;
            $hasIndex = $hasIndex || $reference->targetKind === 30040;
            $onlyArticlesAndIndexes = $onlyArticlesAndIndexes && in_array($reference->targetKind, [30023, 30040], true);
            if ($reference->targetKind === null || $reference->targetKind === 30040) {
                continue;
            }
            $leafKinds[$reference->targetKind] = true;
        }

        if ($articleCount === 1 && $hasIndex && $onlyArticlesAndIndexes) {
            return 'bookshelf.publication.contents';
        }

        return match (array_keys($leafKinds)) {
            [30023] => 'bookshelf.publication.articles',
            [30041], [] => 'bookshelf.publication.chapters',
            default => 'bookshelf.publication.contents',
        };
    }
}
