<?php

namespace App\Controller\Reader;

use App\Entity\Article;
use App\Enum\KindsEnum;
use App\Repository\EventRepository;
use App\Service\ArticlePublicationIndexer;
use App\Service\EventWorkspace\EventPreviewAccessPolicy;
use App\Service\EventWorkspace\EventWorkspaceScopePolicy;
use App\Service\Reader\ArticleAccessService;
use App\Service\Reader\ArticlePageLoader;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\Reader\HighlightSourceVisibility;
use App\Service\Nostr\NostrNip19Service;
use App\Service\HighlightService;
use App\Service\ReadingListNavigationService;
use App\Service\VanityNameService;
use App\Service\Cache\RedisCacheService;
use App\Util\CommonMark\Converter;
use nostriphant\NIP19\Bech32;
use nostriphant\NIP19\Bits;
use nostriphant\NIP19\Data\NAddr;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use App\Service\Nostr\NostrKeyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\AcceptHeader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class ArticleController  extends AbstractController
{
    public function __construct(
        private readonly VanityNameService $vanityNameService,
        private readonly ContentAuthorAccessPolicy $authorAccess,
    ) {}

    /**
     * Resolve vanity name to npub, or redirect npub to vanity if exists
     * @return string|Response|array Returns npub string, Response redirect, or array with npub and vanity info
     */
    private function resolveVanityOrRedirect(?string $npub, ?string $vanity, string $routeName, array $params, RedisCacheService $metadata, Converter $converter): string|Response|array
    {
        if ($vanity !== null) {
            // Vanity name provided, resolve it to npub and return both
            $vanityObj = $this->vanityNameService->getActiveByVanityName($vanity);
            if ($vanityObj === null) {
                return $this->renderLocally('pages/article_not_found.html.twig', [
                    'message' => 'Profile not found for vanity name: ' . $vanity,
                    'searchQuery' => $vanity,
                    'localOnly' => true,
                ], $metadata, $converter);
            }
            $this->authorAccess->assertReadable($vanityObj->getNpub());
            return [
                'npub' => $vanityObj->getNpub(),
                'vanity' => $vanity,
                'useVanity' => true
            ];
        }

        if ($npub !== null) {
            $this->authorAccess->assertReadable($npub);
            // Npub provided, check if it has a vanity name and redirect
            $vanityObj = $this->vanityNameService->getActiveByNpub($npub);
            if ($vanityObj !== null && ($params['slug'] ?? null) !== '') {
                return $this->redirectToRoute($routeName, array_merge(['vanity' => $vanityObj->getVanityName()], $params), 301);
            }
            return [
                'npub' => $npub,
                'vanity' => null,
                'useVanity' => false
            ];
        }

        return $this->renderLocally('pages/article_not_found.html.twig', [
            'message' => 'Profile not found.',
            'searchQuery' => '',
            'localOnly' => true,
        ], $metadata, $converter);
    }
    /** Legacy article addresses resolve through the local article page. */
    #[Route('/article/{naddr}', name: 'article-naddr', requirements: ['naddr' => '^(naddr1[0-9a-zA-Z]+)$'])]
    public function naddr($naddr, NostrNip19Service $nip19): Response
    {
        try {
            $this->validateNaddrTlv($naddr);
            $address = $nip19->decode($naddr);
            if (!isset($address['pubkey'], $address['identifier'], $address['kind'])
                || !is_string($address['pubkey']) || !preg_match('/^[a-f0-9]{64}$/i', $address['pubkey'])
                || !is_string($address['identifier']) || !is_int($address['kind'])) {
                throw new \InvalidArgumentException();
            }
            $npub = $nip19->encodeNpub($address['pubkey']);
        } catch (\Throwable) {
            throw $this->createNotFoundException('Invalid address.');
        }
        $this->authorAccess->assertReadable($address['pubkey']);
        if (in_array($address['kind'], [KindsEnum::LONGFORM->value, KindsEnum::LONGFORM_DRAFT->value], true)) {
            $isDraft = $address['kind'] === KindsEnum::LONGFORM_DRAFT->value;
            $empty = $address['identifier'] === '';
            $route = $isDraft ? ($empty ? 'author-draft-empty' : 'author-draft-slug') : ($empty ? 'author-article-empty' : 'author-article-slug');
            $parameters = $empty ? ['npub' => $npub] : ['npub' => $npub, 'slug' => $address['identifier']];
            if (!$isDraft && !empty($address['relays'])) {
                $parameters['source'] = $naddr;
            }
            return $this->redirectToRoute($route, $parameters);
        }
        return $this->redirectToRoute('nevent', ['nevent' => $naddr]);
    }

    private function validateNaddrTlv(string $naddr): void
    {
        $encoded = strtolower($naddr);
        if (!str_starts_with($encoded, 'naddr1') || strlen($encoded) < 13) {
            throw new \InvalidArgumentException();
        }
        $values = [];
        foreach (str_split(substr($encoded, 6, -6)) as $character) {
            $value = strpos(Bech32::BECH32_CHARSET, $character);
            if ($value === false) {
                throw new \InvalidArgumentException();
            }
            $values[] = $value;
        }
        $bytes = Bits::decode($values);
        $required = [];
        for ($offset = 0, $count = count($bytes); $offset < $count;) {
            if ($offset + 2 > $count) {
                throw new \InvalidArgumentException();
            }
            $type = $bytes[$offset++];
            $length = $bytes[$offset++];
            if ($offset + $length > $count || ($type === 2 && $length !== 32) || ($type === 3 && $length !== 4)) {
                throw new \InvalidArgumentException();
            }
            if (in_array($type, [0, 2, 3], true)) {
                if (isset($required[$type])) {
                    throw new \InvalidArgumentException();
                }
                $required[$type] = true;
            }
            $offset += $length;
        }
        if (!isset($required[0], $required[2], $required[3])) {
            throw new \InvalidArgumentException();
        }
    }

    #[Route('/article/d/{slug}/draft', name: 'draft-slug', requirements: ['slug' => '.+'], priority: 10)]
    public function draftSlug($slug, EntityManagerInterface $entityManager, RedisCacheService $metadata, Converter $converter): Response
    {
        // Drafts require authentication
        if (!$this->getUser()) {
            throw $this->createAccessDeniedException('You must be logged in to view drafts.');
        }

        try {
            $key = new NostrKeyService();
            $currentPubkey = $key->convertToHex($this->getUser()->getUserIdentifier());
        } catch (\Throwable) {
            throw $this->createAccessDeniedException('Invalid user identifier.');
        }

        $this->authorAccess->assertReadable($currentPubkey);
        // Only find drafts belonging to the current user
        $repository = $entityManager->getRepository(Article::class);
        $draft = $repository->findOneBy([
            'slug' => $slug,
            'pubkey' => $currentPubkey,
            'kind' => KindsEnum::LONGFORM_DRAFT
        ], ['createdAt' => 'DESC']);

        if (!$draft) {
            return $this->renderLocally('pages/article_not_found.html.twig', [
                'message' => 'Draft not found or you do not have permission to view it.',
                'searchQuery' => $slug,
                'localOnly' => true,
            ], $metadata, $converter);
        }

        // Redirect to the full author-draft-slug route
        try {
            $npub = $key->convertPublicKeyToBech32($currentPubkey);
        } catch (\Throwable) {
            throw $this->createNotFoundException('Could not encode author key.');
        }
        return $this->redirectToRoute('author-draft-slug', ['npub' => $npub, 'slug' => $slug]);
    }

    /**
     * Handles disambiguation for articles with the same slug by different authors.
     * If only one found, redirects to 'author-article-slug'.
     *
     * @param $slug
     * @param EntityManagerInterface $entityManager
     * @return Response
     */
    #[Route('/article/d/{slug}', name: 'article-slug', requirements: ['slug' => '.+'], priority: 10)]
    public function disambiguation($slug, EntityManagerInterface $entityManager, RedisCacheService $metadata, Converter $converter): Response
    {
        $repository = $entityManager->getRepository(Article::class);
        $articles = $repository->findBy(['slug' => $slug, 'kind' => KindsEnum::LONGFORM], ['createdAt' => 'DESC']);
        $count = count($articles);
        if ($count === 0) {
            return $this->renderLocally('pages/article_not_found.html.twig', [
                'message' => 'reading_list_editor.article.not_found',
                'searchQuery' => $slug,
                'localOnly' => true,
                'translateMessage' => true,
            ], $metadata, $converter);
        }

        $articles = array_values(array_filter(
            $articles,
            fn (Article $article): bool => !$this->authorAccess->isSuppressed($article->getPubkey()),
        ));
        if ($articles === []) {
            throw $this->createNotFoundException('Content not found.');
        }

        // Group articles by author (pubkey)
        $articlesByAuthor = [];
        foreach ($articles as $article) {
            $pubkey = $article->getPubkey();
            if (!isset($articlesByAuthor[$pubkey])) {
                $articlesByAuthor[$pubkey] = [];
            }
            $articlesByAuthor[$pubkey][] = $article;
        }

        $uniqueAuthors = count($articlesByAuthor);

        // If only one author, redirect to their most recent article (already sorted by createdAt DESC)
        if ($uniqueAuthors === 1) {
            try {
                $key = new NostrKeyService();
                $npub = $key->convertPublicKeyToBech32($articles[0]->getPubkey());
            } catch (\Throwable) {
                throw $this->createNotFoundException('Invalid author key.');
            }
            return $this->redirectToRoute('author-article-slug', ['npub' => $npub, 'slug' => $slug]);
        }

        // Multiple authors: show disambiguation page with one article per author (most recent)
        $authors = [];
        $key = new NostrKeyService();
        $uniqueArticles = [];
        foreach ($articlesByAuthor as $pubkey => $authorArticles) {
            // Get the most recent article for this author (first in array due to DESC sort)
            $mostRecentArticle = $authorArticles[0];
            $uniqueArticles[] = $mostRecentArticle;
            try {
                $npubEncoded = $key->convertPublicKeyToBech32($pubkey);
            } catch (\Throwable) {
                continue; // Skip authors with malformed pubkeys
            }
            $authors[] = [
                'npub' => $npubEncoded,
                'pubkey' => $pubkey,
                'createdAt' => $mostRecentArticle->getCreatedAt(),
            ];
        }

        return $this->renderLocally('pages/article_disambiguation.html.twig', [
            'slug' => $slug,
            'authors' => $authors,
            'articles' => $uniqueArticles
        ], $metadata, $converter);
    }

    #[Route('/p/{npub}/d/{slug}/draft', name: 'author-draft-slug', requirements: ['slug' => '.+'], priority: 5)]
    #[Route('/p/{npub}/d-empty/draft', name: 'author-draft-empty', defaults: ['slug' => ''], priority: 10)]
    #[Route('/{vanity}/d/{slug}/draft', name: 'author-vanity-draft-slug', requirements: ['slug' => '.+'], priority: 5)]
    public function authorDraft(
        $slug,
        ArticlePageLoader $articlePageLoader,
        RedisCacheService $metadata,
        Converter $converter,
        $npub = null,
        $vanity = null
    ): Response
    {
        $resolved = $this->resolveVanityOrRedirect($npub, $vanity, 'author-vanity-draft-slug', ['slug' => $slug], $metadata, $converter);
        if ($resolved instanceof Response) {
            return $resolved;
        }

        $npub = $resolved['npub'];

        try {
            $page = $articlePageLoader->loadDraftArticle($npub, $slug, $this->getUser());
        } catch (\InvalidArgumentException) {
            throw $this->createNotFoundException('Invalid author identifier.');
        }

        if ($page->isNotFound()) {
            return $this->renderLocally('pages/article_not_found.html.twig', [
                ...$page->notFoundTemplateParameters(),
                'localOnly' => true,
            ], $metadata, $converter);
        }

        return $this->renderLocally('pages/article.html.twig', $page->articleTemplateParameters(), $metadata, $converter);
    }
    #[Route('/p/{npub}/d/{slug}/aside', name: 'article-aside-frame', requirements: ['slug' => '.+'], priority: 6)]
    #[Route('/p/{npub}/d-empty/aside', name: 'article-empty-aside-frame', defaults: ['slug' => ''], priority: 10)]
    public function articleAsideFrame(
        string $slug,
        ArticlePublicationIndexer $publicationIndexer,
        string $npub,
        RedisCacheService $metadata,
        Converter $converter,
    ): Response {
        $this->authorAccess->assertReadable($npub);
        $publications = [];
        try {
            $key = new NostrKeyService();
            $pubkey = $key->convertToHex($npub);
            $publications = $publicationIndexer->findPublicationsForArticle($pubkey, $slug);
        } catch (\Throwable) {}

        return $this->renderLocally('pages/_article_aside_frame.html.twig', [
            'publications' => $publications,
        ], $metadata, $converter);
    }

    #[Route('/p/{npub}/d/{slug}/list-nav', name: 'article-list-nav-frame', requirements: ['slug' => '.+'], priority: 6)]
    #[Route('/p/{npub}/d-empty/list-nav', name: 'article-empty-list-nav-frame', defaults: ['slug' => ''], priority: 10)]
    public function articleListNavFrame(
        string $slug,
        ReadingListNavigationService $readingListNavigation,
        string $npub,
        RedisCacheService $metadata,
        Converter $converter,
    ): Response {
        $this->authorAccess->assertReadable($npub);
        $listNav = null;
        try {
            $key = new NostrKeyService();
            $pubkey = $key->convertToHex($npub);
            $listNav = $readingListNavigation->findNavigation('30023:' . $pubkey . ':' . $slug);
        } catch (\Throwable) {}

        return $this->renderLocally('pages/_article_list_nav_frame.html.twig', [
            'listNav' => $listNav,
        ], $metadata, $converter);
    }

    #[Route('/p/{npub}/d/{slug}/comments', name: 'article-comments-frame', requirements: ['slug' => '.+'], priority: 6)]
    #[Route('/p/{npub}/d-empty/comments', name: 'article-empty-comments-frame', defaults: ['slug' => ''], priority: 10)]
    public function articleCommentsFrame(
        string $slug,
        string $npub,
        RedisCacheService $metadata,
        Converter $converter,
    ): Response {
        $this->authorAccess->assertReadable($npub);
        try {
            $key = new NostrKeyService();
            $pubkey = $key->convertToHex($npub);
            $articleRoot = '30023:' . $pubkey . ':' . $slug;
        } catch (\Throwable) {
            return $this->renderLocally('pages/_article_comments_frame.html.twig', [], $metadata, $converter);
        }

        return $this->renderLocally('pages/_article_comments_frame.html.twig', [
            'articleRoot' => $articleRoot,
            'articlePubkey' => $pubkey,
        ], $metadata, $converter);
    }

    #[Route('/p/{npub}/d/{slug}/highlights', name: 'article-highlights-frame', requirements: ['slug' => '.+'], priority: 6)]
    #[Route('/p/{npub}/d-empty/highlights', name: 'article-empty-highlights-frame', defaults: ['slug' => ''], priority: 10)]
    public function articleHighlightsFrame(
        string $slug,
        string $npub,
        HighlightService $highlightService,
        HighlightSourceVisibility $highlightSources,
        RedisCacheService $metadata,
        Converter $converter,
    ): Response {
        $this->authorAccess->assertReadable($npub);
        $highlights = [];
        $isAnonymous = $highlightSources->isAnonymous();

        try {
            $key = new NostrKeyService();
            $pubkey = $key->convertToHex($npub);
            $articleCoordinate = '30023:' . $pubkey . ':' . $slug;
            if (!$isAnonymous) {
                $highlights = $highlightService->getHighlightsForArticleFromDatabase($articleCoordinate);
            }
        } catch (\Throwable) {
            // Best-effort only
        }

        if ($isAnonymous && isset($articleCoordinate)) {
            $highlights = $highlightService->getHighlightsForArticleFromDatabase($articleCoordinate);
        }

        $response = $this->renderLocally('pages/_article_highlights_frame.html.twig', [
            'highlights' => $highlightSources->filter($highlights),
        ], $metadata, $converter);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/p/{npub}/d/{slug}/related', name: 'article-related-frame', requirements: ['slug' => '.+'], priority: 6)]
    #[Route('/p/{npub}/d-empty/related', name: 'article-empty-related-frame', defaults: ['slug' => ''], priority: 10)]
    public function articleRelatedFrame(
        string $slug,
        string $npub,
        EntityManagerInterface $entityManager,
        ArticleAccessService $articleAccess,
        RedisCacheService $metadata,
        Converter $converter,
    ): Response {
        $this->authorAccess->assertReadable($npub);
        $article = null;

        try {
            $key = new NostrKeyService();
            $pubkey = $key->convertToHex($npub);
            $article = $entityManager->getRepository(Article::class)->findOneBy([
                'slug' => $slug,
                'pubkey' => $pubkey,
                'kind' => KindsEnum::LONGFORM,
            ], ['createdAt' => 'DESC']);

            if ($article?->isEssayistExclusive() && !$articleAccess->canViewEssayistExclusive($this->getUser(), $article)) {
                $article = null;
            }
        } catch (\Throwable) {
            $article = null;
        }

        return $this->renderLocally('pages/_article_related_frame.html.twig', [
            'article' => $article,
        ], $metadata, $converter);
    }

    #[Route('/p/{npub}/d/{slug}', name: 'author-article-slug', requirements: ['slug' => '.+'], priority: 5)]
    #[Route('/p/{npub}/d-empty', name: 'author-article-empty', defaults: ['slug' => ''], priority: 10)]
    #[Route('/{vanity}/d/{slug}', name: 'author-vanity-article-slug', requirements: ['slug' => '.+'], priority: 5)]
    public function authorArticle(
        Request $request,
        $slug,
        ArticlePageLoader $articlePageLoader,
        LoggerInterface $logger,
        RedisCacheService $metadata,
        Converter $converter,
        EventPreviewAccessPolicy $previewAccess,
        EventRepository $events,
        $npub = null,
        $vanity = null
    ): Response
    {
        $source = $request->query->all()['source'] ?? null;
        $source = is_string($source) && str_starts_with($source, 'naddr1') ? $source : null;
        $parameters = ['slug' => $slug];
        if ($source !== null) {
            $parameters['source'] = $source;
        }
        $resolved = $this->resolveVanityOrRedirect($npub, $vanity, 'author-vanity-article-slug', $parameters, $metadata, $converter);
        if ($resolved instanceof Response) {
            return $resolved;
        }

        $npub = $resolved['npub'];

        try {
            $page = $articlePageLoader->loadPublicArticle($npub, $slug, $this->getUser(), $this->prefersMarkdown($request));
        } catch (\InvalidArgumentException) {
            throw $this->createNotFoundException('Invalid author identifier.');
        }

        if ($page->isNotFound()) {
            $kind = KindsEnum::LONGFORM->value;
            $pubkey = $page->missingPubkey;
            $fetchIdentifier = $pubkey !== null && $this->canFetchMissingArticle($pubkey, $slug, $previewAccess, $events, $logger)
                ? ($this->matchingArticleSource($source, $pubkey, $slug) ?? "$kind:$pubkey:$slug")
                : null;
            $response = new Response(status: Response::HTTP_NOT_FOUND, headers: ['Cache-Control' => 'private, no-store']);
            return $this->renderLocally('pages/article_not_found.html.twig', [
                ...$page->notFoundTemplateParameters(),
                'localOnly' => true,
                'translateMessage' => true,
                'fetchIdentifier' => $fetchIdentifier,
            ], $metadata, $converter, $response);
        }

        if ($page->requiresAccess()) {
            return $this->renderLocally('pages/article_essayist_access_required.html.twig', [], $metadata, $converter);
        }

        if ($page->markdown !== null) {
            return new Response($page->markdown, headers: [
                'Content-Type' => 'text/markdown; charset=UTF-8',
                'Vary' => 'Accept',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        try {
            $response = $this->renderLocally('pages/article.html.twig', $page->articleTemplateParameters(), $metadata, $converter);
            $response->setVary('Accept', false);

            return $response;
        } catch (\Throwable $e) {
            $logger->critical('ARTICLE RENDER CRASHED', [
                'error' => $e->getMessage(),
                'class' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => substr($e->getTraceAsString(), 0, 2000),
                'slug' => $slug,
                'is_anonymous' => $this->getUser() === null,
            ]);
            throw $e;
        }
    }

    private function canFetchMissingArticle(string $pubkey, string $slug, EventPreviewAccessPolicy $access, EventRepository $events, LoggerInterface $logger): bool
    {
        $kind = KindsEnum::LONGFORM->value;
        if (!$access->canFetchAddress($kind, $pubkey, $slug)) {
            return false;
        }

        try {
            $event = $events->findByNaddr($kind, $pubkey, $slug);
        } catch (\Throwable $exception) {
            $logger->error('Could not check the local event before offering article fetch.', ['exception' => $exception]);

            return false;
        }

        if ($event === null) {
            return true;
        }

        $tags = $event->getTags();
        foreach ($tags as $tag) {
            // Protected longform may require Essayist access. A raw event
            // alone cannot establish entitlement without its projection.
            if (($tag[0] ?? null) === '-') {
                return false;
            }
        }

        return !EventWorkspaceScopePolicy::isScoped($tags) && $access->isReadable($event);
    }

    private function matchingArticleSource(?string $source, string $pubkey, string $slug): ?string
    {
        if ($source === null) {
            return null;
        }

        try {
            $this->validateNaddrTlv($source);
            $data = (new Bech32($source))->data;
        } catch (\Throwable) {
            return null;
        }

        return $data instanceof NAddr
            && (int) $data->kind === KindsEnum::LONGFORM->value
            && strtolower($data->pubkey) === $pubkey
            && $data->identifier === $slug
            ? $source
            : null;
    }

    private function prefersMarkdown(Request $request): bool
    {
        $header = implode(',', $request->headers->all('accept'));
        if (stripos($header, 'text/markdown') === false) {
            return false;
        }

        $accept = AcceptHeader::fromString($header);
        $markdown = $accept->get('text/markdown; charset=UTF-8');
        if ($markdown === null || strcasecmp($markdown->getValue(), 'text/markdown') !== 0 || $markdown->getQuality() <= 0) {
            return false;
        }

        $html = $accept->get('text/html; charset=UTF-8');

        return $markdown->getQuality() > ($html?->getQuality() ?? 0);
    }

    private function renderLocally(string $view, array $parameters, RedisCacheService $metadata, Converter $converter, ?Response $response = null): Response
    {
        return $metadata->withLocalMetadataOnly(fn (): Response => $converter->withLocalRendering(
            fn (): Response => $this->render($view, $parameters, $response),
        ));
    }
}
