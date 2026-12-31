<?php

declare(strict_types=1);

namespace App\Controller\Bookshelf;

use App\Bookshelf\BookshelfBookPresentation;
use App\Bookshelf\BookContainingIndexes;
use App\Bookshelf\BookshelfMagazineLinks;
use App\Bookshelf\BookshelfReaderContents;
use App\Bookshelf\BookshelfReaderTraversalSigner;
use App\Util\CommonMark\Converter;
use AsciiDocConverter;
use DecentNewsroom\BookshelfBundle\Navigation\BookshelfNavigationTrait;
use DecentNewsroom\BookshelfBundle\Service\Bookshelf\BookshelfDirectoryService;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class BookshelfReadController extends AbstractController
{
    use BookshelfNavigationTrait;

    #[Route('/bookshelf/{id}', name: 'bookshelf_read_native_fallback', requirements: ['id' => '[a-fA-F0-9]{64}'], methods: ['GET'], priority: 10)]
    public function read(
        string $id,
        Request $request,
        BookshelfBookPresentation $bookPresentation,
        BookshelfReaderContents $readerContents,
        BookshelfDirectoryService $directoryService,
        LoggerInterface $logger,
        BookshelfReaderTraversalSigner $signer,
        AsciiDocConverter $converter,
    ): Response {
        $query = trim((string) $request->query->get('q', ''));
        $directoryContext = $this->directoryContext($directoryService);
        $source = $readerContents->source(strtolower($id));
        if ($source !== null && $readerContents->indexAtPath($source, []) === null) {
            throw $this->createNotFoundException();
        }
        $book = $source === null ? null : $bookPresentation->readerBookFromEvent($source);
        if ($source === null) {
            $logger->warning('Bookshelf index unavailable; reader can be retried.', ['event_id' => $id]);
        }

        return $this->render($book !== null ? 'bookshelf/read_nested.html.twig' : 'bookshelf/read_unavailable.html.twig', [
            'bookshelfNav' => $this->buildBookshelfNav($this->getUser() !== null),
            ...$directoryContext,
            'book' => $book,
            'available' => $source !== null,
            'query' => $query,
            'readerId' => strtolower($id),
            ...$this->levelParameters(strtolower($id), [], [], $book === null ? null : $source, $readerContents, $signer, $converter, $logger),
        ], new Response(
            status: $source === null ? Response::HTTP_SERVICE_UNAVAILABLE : Response::HTTP_OK,
            headers: ['Cache-Control' => 'private, no-store'],
        ));
    }

    #[Route('/bookshelf/{id}/containing-indexes', name: 'bookshelf_reader_containing_indexes', requirements: ['id' => '[a-fA-F0-9]{64}'], methods: ['GET'])]
    public function containingIndexes(string $id, BookshelfReaderContents $readerContents, BookContainingIndexes $containingIndexes, ?BookshelfMagazineLinks $magazines = null): Response
    {
        $id = strtolower($id);
        $source = $readerContents->source($id);
        if ($source === null || $readerContents->indexAtPath($source, []) === null) {
            throw $this->createNotFoundException();
        }
        $coordinate = $readerContents->publicCoordinate($source);
        if ($coordinate === null) {
            throw $this->createNotFoundException();
        }

        $parents = $containingIndexes->forIndex($coordinate, $id);
        return $this->render('bookshelf/_containing_indexes.html.twig', [
            'eventId' => $id,
            'containingIndexes' => $parents,
            'magazineLinks' => $magazines?->find($coordinate, $parents) ?? [],
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/bookshelf/{id}/contents', name: 'bookshelf_reader_contents', requirements: ['id' => '[a-fA-F0-9]{64}'], methods: ['GET'])]
    public function contents(
        string $id,
        Request $request,
        BookshelfReaderContents $readerContents,
        BookshelfReaderTraversalSigner $signer,
        AsciiDocConverter $converter,
        LoggerInterface $logger,
    ): Response {
        $id = strtolower($id);
        [$path, $boundRevisions] = $this->requestTraversal($id, $request, $signer);
        $root = $readerContents->source($id);
        $revisions = [];
        $source = $root === null ? null : $readerContents->indexAtPath($root, $path, $boundRevisions, $revisions);

        return $this->render('bookshelf/_reader_contents.html.twig', [
            ...$this->levelParameters($id, $path, $revisions, $source, $readerContents, $signer, $converter, $logger),
            'retryUrl' => $source === null ? $request->getRequestUri() : null,
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/bookshelf/{id}/chapter/{position}', name: 'bookshelf_reader_chapter', requirements: ['id' => '[a-fA-F0-9]{64}', 'position' => '0|[1-9][0-9]{0,8}'], methods: ['GET'])]
    #[Route('/bookshelf/{id}/index-body', name: 'bookshelf_reader_index_body', requirements: ['id' => '[a-fA-F0-9]{64}'], defaults: ['position' => -1], methods: ['GET'])]
    public function chapter(
        string $id,
        int $position,
        Request $request,
        BookshelfReaderContents $readerContents,
        BookshelfReaderTraversalSigner $signer,
        AsciiDocConverter $converter,
        LoggerInterface $logger,
    ): Response {
        $id = strtolower($id);
        [$path, $revisions] = $this->requestTraversal($id, $request, $signer, $position);
        $root = $readerContents->source($id);
        $chapter = $root === null ? null : $readerContents->chapterAtPath($root, $path, $revisions, $position);
        if ($chapter !== null) {
            $chapter['html'] = $this->renderBody($chapter['id'], $chapter['content'], $readerContents, $converter, $logger);
        }

        return $this->render('bookshelf/_reader_chapter.html.twig', [
            'rootId' => $id, 'path' => $path, 'position' => $position, 'chapter' => $chapter,
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/bookshelf/{id}/entry/{position}', name: 'bookshelf_reader_entry', requirements: ['id' => '[a-fA-F0-9]{64}', 'position' => '0|[1-9][0-9]{0,8}'], methods: ['GET'])]
    public function entry(
        string $id,
        int $position,
        Request $request,
        BookshelfReaderContents $readerContents,
        BookshelfReaderTraversalSigner $signer,
        AsciiDocConverter $converter,
        Converter $markdown,
        LoggerInterface $logger,
    ): Response {
        $id = strtolower($id);
        [$path, $revisions] = $this->requestTraversal($id, $request, $signer, $position);
        $root = $readerContents->source($id);
        $source = $root === null ? null : $readerContents->indexAtPath($root, $path, $revisions);
        $entry = $source === null ? null : $readerContents->entry($source, $position);
        if ($entry === null || !$entry['available'] || $entry['kind'] === 30040) {
            throw $this->createNotFoundException();
        }
        if ($entry['kind'] === 30041) {
            $entry['html'] = $this->renderBody($entry['id'], $entry['content'], $readerContents, $converter, $logger);
        } elseif ($entry['kind'] === 30817 && $entry['event'] !== null) {
            $content = (string) $entry['event']->content;
            try {
                $entry['html'] = $markdown->withLocalRendering(fn (): string => $markdown->convertToHTML($content, 'markdown', 30817, renderMedia: false));
            } catch (\Throwable $exception) {
                $logger->warning('Bookshelf event conversion failed.', ['event_id' => $entry['id'], 'exception' => $exception]);
                $entry['html'] = '<pre>' . htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
            }
        }

        return $this->render('bookshelf/_reader_fetched_entry.html.twig', [
            'entry' => $entry,
            'headingTag' => $path === [] ? 'h2' : 'h3',
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    /** @return array{list<int>, list<string>} */
    private function requestTraversal(
        string $id,
        Request $request,
        BookshelfReaderTraversalSigner $signer,
        ?int $chapterPosition = null,
    ): array {
        $rawPath = $request->query->get('path', '');
        $rawPage = $request->query->get('page', '1');
        if (($rawPath !== '' && !preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\.(?:0|[1-9][0-9]{0,8})){0,4}$/D', $rawPath))
            || !preg_match('/^(?:[1-9][0-9]?|100)$/D', $rawPage)) {
            throw $this->createNotFoundException();
        }
        $path = $rawPath === '' ? [] : array_map(intval(...), explode('.', $rawPath));
        $page = (int) $rawPage;
        $rawRevisions = $request->query->get('revisions', '');
        $signature = $request->query->get('signature', '');
        if (!is_string($rawRevisions) || !is_string($signature)
            || strlen($rawRevisions) > 5 * 65) {
            throw $this->createNotFoundException();
        }
        $revisions = $rawRevisions === '' ? [] : explode(',', $rawRevisions);
        foreach ($revisions as $revision) {
            if (preg_match('/^[0-9a-f]{64}$/D', $revision) !== 1) {
                throw $this->createNotFoundException();
            }
        }
        if ($chapterPosition !== null) {
            if (count($revisions) !== count($path)
                || !$signer->isValidChapter($id, $path, $revisions, $chapterPosition, $signature)) {
                throw $this->createNotFoundException();
            }
        } elseif ($path !== []) {
            $boundCount = count($revisions);
            if (($boundCount !== count($path) && !($page === 1 && $boundCount === count($path) - 1))
                || !$signer->isValid($id, $path, $revisions, $signature)) {
                throw $this->createNotFoundException();
            }
        }
        if ($chapterPosition === null && $path === [] && ($revisions !== [] || $signature !== '')) {
            throw $this->createNotFoundException();
        }

        return [$path, $revisions];
    }

    /** @param list<int> $path @param list<string> $revisions @return array<string, mixed> */
    private function levelParameters(
        string $id,
        array $path,
        array $revisions,
        ?object $source,
        BookshelfReaderContents $readerContents,
        BookshelfReaderTraversalSigner $signer,
        AsciiDocConverter $converter,
        LoggerInterface $logger,
    ): array {
        $contents = $source === null ? null : $readerContents->level($source);
        $childSignatures = $entrySignatures = [];
        if ($contents !== null) {
            foreach ($contents['entries'] as &$entry) {
                if (!$entry['available'] && !$entry['invalid']) {
                    $entrySignatures[$entry['position']] = $signer->signChapter($id, $path, $revisions, $entry['position']);
                }
                if ($entry['kind'] === 30040 && !$entry['invalid'] && count($path) < 5) {
                    $childSignatures[$entry['position']] = $signer->sign($id, [...$path, $entry['position']], $revisions);
                } elseif ($entry['kind'] === 30041 && $entry['available']) {
                    $entry['html'] = $this->renderBody($entry['id'], $entry['content'], $readerContents, $converter, $logger);
                }
            }
            unset($entry);
        }
        $indexContent = (string) ($source->content ?? '');

        return [
            'rootId' => $id, 'path' => $path, 'page' => 1,
            'contents' => $contents,
            'indexMetadata' => $path === [] || $source === null ? null : $readerContents->indexMetadata($source),
            'revisions' => $revisions,
            'childSignatures' => $childSignatures,
            'entrySignatures' => $entrySignatures,
            'indexBody' => $source !== null && $indexContent !== ''
                ? $this->renderBody($source->id, $indexContent, $readerContents, $converter, $logger) : null,
        ];
    }

    private function renderBody(
        string $eventId,
        string $content,
        BookshelfReaderContents $readerContents,
        AsciiDocConverter $converter,
        LoggerInterface $logger,
    ): string {
        try {
            return $readerContents->renderedBody($eventId, $content, fn (): string => $converter->convert($content));
        } catch (\Throwable $exception) {
            $logger->warning('Bookshelf chapter conversion failed.', [
                'event_id' => $eventId, 'error' => $exception->getMessage(),
            ]);

            return '<pre>' . htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
        }
    }

    /** @return array{directoryTags: array<int, array<int, string>>, directoryCoordinates: string[], directoryIdentifier: string} */
    private function directoryContext(BookshelfDirectoryService $directoryService): array
    {
        $tags = [];
        $coordinates = [];
        $user = $this->getUser();
        if ($user !== null) {
            $npub = strtolower(trim((string) $user->getUserIdentifier()));
            if (str_starts_with($npub, 'nostr:')) {
                $npub = substr($npub, 6);
            }
            $pubkey = PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub');
            $tags = $directoryService->getEditableTagsForUser($pubkey);
            foreach ($directoryService->extractBookReferences($tags) as $reference) {
                if ($reference['coordinate'] !== null) {
                    $coordinates[] = $reference['coordinate'];
                }
            }
        }

        return [
            'directoryTags' => $tags,
            'directoryCoordinates' => $coordinates,
            'directoryIdentifier' => BookshelfDirectoryService::IDENTIFIER,
        ];
    }
}
