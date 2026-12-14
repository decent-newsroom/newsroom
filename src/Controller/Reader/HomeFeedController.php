<?php

declare(strict_types=1);

namespace App\Controller\Reader;

use App\Dto\EventWorkspace\EventPresentation;
use App\Dto\UserMetadata;
use App\Entity\Article;
use App\Entity\Event;
use App\Entity\User;
use App\Enum\KindsEnum;
use App\Repository\ArticleRepository;
use App\Repository\EventRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Cache\RedisViewStore;
use App\Service\EventWorkspace\EventPreviewAccessPolicy;
use App\Service\EventWorkspace\EventWorkspaceScopePolicy;
use App\Service\LatestArticles\LatestArticlesExclusionPolicy;
use App\Service\Nostr\UserProfileService;
use App\Service\MutedPubkeysService;
use App\Service\Search\ContentSearchService;
use App\Service\UserMuteListService;
use App\Service\HighlightFeedService;
use App\Service\Nostr\NostrKeyService;
use App\Service\Reader\ContentStreamBuilder;
use App\Service\Reader\PublicationIndexStream;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\Reader\FeaturedWritersFeed;
use App\Service\Reader\FeaturedWritersRecommendations;
use App\Service\Reader\HighlightSourceVisibility;
use App\Service\Reader\PublicArticleSelection;
use App\Util\ForumTopics;
use Pagerfanta\Adapter\ArrayAdapter;
use Pagerfanta\Pagerfanta;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;

use Psr\Log\LoggerInterface;
use App\Service\Nostr\NostrNip19Service;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class HomeFeedController extends AbstractController
{
    private const ACTIVITY_CANDIDATES = 30;

    #[Route('/home/stream', name: 'home_feed_stream', methods: ['GET'], priority: 20)]
    #[Route('/', name: 'home', methods: ['GET'])]
    public function contentStream(
        Request $request,
        RedisCacheService $redisCacheService,
        RedisViewStore $viewStore,
        LatestArticlesExclusionPolicy $exclusionPolicy,
        ArticleRepository $articleRepository,
        EventRepository $eventRepository,
        UserProfileService $userProfileService,
        UserMuteListService $userMuteListService,
        LoggerInterface $logger,
        FeaturedWritersFeed $featuredWriters,
        FeaturedWritersRecommendations $recommendations,
        ContentStreamBuilder $streamBuilder,
        ContentAuthorAccessPolicy $authorAccess,
        PublicationIndexStream $publicationIndexes,
        ?PublicArticleSelection $selection = null,
    ): Response {
        $user = $this->getUser();
        $npub = $user instanceof User ? $user->getNpub() : null;
        $reader = $npub === null ? null : (new NostrKeyService())->convertToHex($npub);
        $muted = $reader === null ? [] : $userMuteListService->getMutedPubkeysStrict($reader);
        $excludedPubkeys = array_values(array_unique([...$exclusionPolicy->getAllExcludedPubkeys(), ...$muted]));
        $latest = $this->latestArticlesData($viewStore, $exclusionPolicy, $articleRepository, $eventRepository, $excludedPubkeys);
        $featured = $featuredWriters->articles($selection);
        $rows = $streamBuilder->build([
            ['type' => 'article', 'items' => $latest['articles']],
            ['type' => 'article', 'items' => $featured, 'label' => 'content_stream.source.featured'],
            ['type' => 'magazine', 'items' => $publicationIndexes->load(muted: array_fill_keys($muted, true))['items']],
        ]);
        $pubkeys = [];
        foreach ($rows as $row) {
            $item = $row['item'];
            $pubkeys[] = (string) match (true) {
                $item instanceof Article => $item->getPubkey(),
                is_array($item) => $item['pubkey'] ?? '',
                default => $item->pubkey ?? '',
            };
        }
        $excluded = array_fill_keys([...$authorAccess->suppressedPubkeys($pubkeys), ...$excludedPubkeys], true);
        $rows = array_values(array_filter(
            $rows,
            static fn (int $index): bool => !isset($excluded[$pubkeys[$index]]),
            ARRAY_FILTER_USE_KEY,
        ));
        $pager = new Pagerfanta(new ArrayAdapter($rows));
        $pager->setMaxPerPage(20);
        $pager->setCurrentPage(min(max(1, $request->query->getInt('page', 1)), max(1, $pager->getNbPages())));
        $pageRows = iterator_to_array($pager->getCurrentPageResults());
        try {
            $featuredPeople = $recommendations->load($pager->getCurrentPage(), array_keys($excluded), $reader, null);
        } catch (\Throwable $e) {
            $logger->error('Home stream: failed to load writer recommendations', ['exception' => $e]);
            $featuredPeople = null;
        }

        $authorsMetadata = $latest['authorsMetadata'];
        $visibleAuthors = [];
        foreach ($pageRows as $row) {
            if ($row['type'] === 'article') {
                $item = $row['item'];
                $pubkey = $item instanceof Article ? $item->getPubkey() : ($item->pubkey ?? null);
                if (is_string($pubkey) && !isset($authorsMetadata[$pubkey]) && PublicKey::fromHex(strtolower(trim($pubkey))) !== null) {
                    $visibleAuthors[$pubkey] = $pubkey;
                }
            }
        }
        if ($visibleAuthors !== []) {
            foreach ($redisCacheService->getMultipleMetadata(array_values($visibleAuthors), refreshOnMiss: false) as $pubkey => $profile) {
                $authorsMetadata[$pubkey] = $profile->toStdClass();
            }
        }

        $parameters = [
            'rows' => $pageRows,
            'featuredPeople' => $featuredPeople,
            'feedBreaks' => $recommendations->positionBreaks($featuredPeople['members'] ?? [], count($pageRows)),
            'pager' => $pager,
            'authorsMetadata' => $authorsMetadata,
        ];
        $homeRoute = $request->attributes->get('_route') === 'home';
        $fullPage = $homeRoute && $request->headers->get('Turbo-Frame') !== 'home-stream-content';
        if ($fullPage) {
            $parameters += [
                'mainTopics' => ForumTopics::TOPICS,
                'hasInterests' => $reader !== null && $eventRepository->findLatestByPubkeyAndKind($reader, KindsEnum::INTERESTS->value) !== null,
                'interestSets' => $reader === null ? [] : $userProfileService->getInterestSets($reader),
            ];
        }

        $response = $this->render($fullPage ? 'home.html.twig' : 'home/_stream.html.twig', $parameters);
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store');
        if ($homeRoute) {
            $response->setVary('Turbo-Frame', false);
        }
        return $response;
    }

    #[Route('/home/recent-activity', name: 'home_recent_activity', methods: ['GET'], priority: 20)]
    public function recentActivity(
        HighlightFeedService $highlightFeed,
        HighlightSourceVisibility $highlightSources,
        EventRepository $eventRepository,
        ArticleRepository $articleRepository,
        EventPreviewAccessPolicy $previewAccess,
        UserMuteListService $userMuteListService,
        ContentAuthorAccessPolicy $authorAccess,
        LatestArticlesExclusionPolicy $exclusionPolicy,
        LoggerInterface $logger,
    ): Response {
        $user = $this->getUser();
        $npub = $user instanceof User ? $user->getNpub() : null;
        $reader = $npub === null ? null : (new NostrKeyService())->convertToHex($npub);
        $muted = $reader === null ? [] : $userMuteListService->getMutedPubkeysStrict($reader);
        $excluded = array_fill_keys([...$exclusionPolicy->getAllExcludedPubkeys(), ...$muted], true);

        $recentHighlight = null;
        try {
            $highlights = $highlightFeed->loadLatestHighlights(self::ACTIVITY_CANDIDATES, refreshOnMiss: false)['highlights'];
            $highlights = array_slice($highlights, 0, self::ACTIVITY_CANDIDATES);
            $pubkeys = array_filter(array_column($highlights, 'pubkey'), 'is_string');
            $excluded += array_fill_keys($authorAccess->suppressedPubkeys(array_values($pubkeys)), true);
            $highlights = array_values(array_filter($highlights, static function (array $highlight) use ($excluded): bool {
                $pubkey = $highlight['pubkey'] ?? null;

                return is_string($pubkey) && preg_match('/^[0-9a-f]{64}$/iD', $pubkey) === 1
                    && !isset($excluded[strtolower($pubkey)])
                    && trim((string) ($highlight['content'] ?? '')) !== '';
            }));
            $recentHighlight = $highlightSources->filterAvailableSources($highlights)[0] ?? null;
        } catch (\Throwable $exception) {
            $logger->warning('Home sidebar: failed to load a recent highlight', ['exception' => $exception]);
        }

        $recentComment = null;
        try {
            $recentComment = $this->recentArticleComment($eventRepository, $articleRepository, $previewAccess, $excluded);
        } catch (\Throwable $exception) {
            $logger->warning('Home sidebar: failed to load a recent comment', ['exception' => $exception]);
        }

        $response = $this->render('home/_recent_activity.html.twig', [
            'recentHighlight' => $recentHighlight,
            'recentComment' => $recentComment,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * @param array<string, true> $excluded
     * @return array{event: Event, article: Article}|null
     */
    private function recentArticleComment(
        EventRepository $events,
        ArticleRepository $articles,
        EventPreviewAccessPolicy $previewAccess,
        array $excluded,
    ): ?array {
        $candidates = $events->findBy(
            ['kind' => KindsEnum::COMMENTS->value],
            ['created_at' => 'DESC', 'id' => 'ASC'],
            self::ACTIVITY_CANDIDATES,
        );
        $comments = [];
        $coordinates = [];
        foreach ($candidates as $comment) {
            $tags = $comment->getTags();
            if (preg_match('/^[0-9a-f]{64}$/D', $comment->getId()) !== 1 || trim($comment->getContent()) === ''
                || in_array('h', array_column($tags, 0), true) || EventPresentation::hasSensitiveTagEvidence($tags)) {
                continue;
            }

            // Match the comment viewer’s first uppercase root reference.
            foreach ($tags as $tag) {
                if (!is_array($tag) || !in_array($tag[0] ?? null, ['A', 'E', 'I'], true)) {
                    continue;
                }

                if ($tag[0] === 'A' && is_string($tag[1] ?? null)
                    && preg_match('/^30023:([0-9a-f]{64}):(.*)$/sD', $tag[1], $root) === 1
                    && !isset($excluded[$root[1]])) {
                    $coordinates[$tag[1]] = ['kind' => KindsEnum::LONGFORM->value, 'pubkey' => $root[1], 'slug' => $root[2]];
                    $comments[$comment->getId()] = $tag[1];
                }
                break;
            }
        }
        if ($comments === []) {
            return null;
        }

        $readable = $previewAccess->readableInventoryEvents(array_values(array_filter(
            $candidates,
            static fn (Event $comment): bool => isset($comments[$comment->getId()]),
        )), $excluded);
        if ($readable === []) {
            return null;
        }

        $roots = $articles->findByCoordinates(array_values($coordinates));
        foreach ($readable as $comment) {
            $coordinate = $comments[$comment->getId()];
            $article = $roots[$coordinate] ?? null;
            $tags = $article?->getRaw()['tags'] ?? null;
            if ($article !== null && !$article->isEssayistExclusive() && is_array($tags)
                && !EventWorkspaceScopePolicy::isScoped($tags) && !EventPresentation::hasSensitiveTagEvidence($tags)
                && $previewAccess->isArticleReadable($article, $coordinates[$coordinate]['pubkey'], $coordinates[$coordinate]['slug'])) {
                return ['event' => $comment, 'article' => $article];
            }
        }

        return null;
    }

    #[Route('/home/tab/{tab}', name: 'home_feed_tab', requirements: ['tab' => 'latest|follows|interests|discussed|foryou|articles|media|featuredpack|activityfeed|updatesfeed'])]
    public function tab(string $tab): Response
    {
        return $this->redirectToRoute('home');
    }

    private function latestArticlesData(
        RedisViewStore $viewStore,
        LatestArticlesExclusionPolicy $exclusionPolicy,
        ArticleRepository $articleRepository,
        EventRepository $eventRepository,
        array $excludedPubkeys,
    ): array {
        $articles = [];
        $authorsMetadata = [];
        $excluded = array_fill_keys($excludedPubkeys, true);
        foreach ($viewStore->fetchLatestArticles() ?? [] as $baseObject) {
            $article = $baseObject['article'] ?? null;
            $pubkey = $article['pubkey'] ?? null;
            if (!is_string($pubkey) || $pubkey === '' || isset($excluded[$pubkey])
                || empty($article['slug']) || empty($article['title'])) {
                continue;
            }

            $author = $authorsMetadata[$pubkey] ?? UserMetadata::fromRedisBaseObject($baseObject, $pubkey)?->toStdClass();
            if ($exclusionPolicy->shouldExcludeArticleData($article, $author)) {
                continue;
            }

            $articles[] = (object) $article;
            if ($author !== null) {
                $authorsMetadata[$pubkey] = $author;
            }
        }

        if ($articles !== []) {
            return ['articles' => $articles, 'authorsMetadata' => $authorsMetadata];
        }

        $candidates = $articleRepository->findLatestForRecentFeed(50, $excludedPubkeys);
        if ($candidates !== []) {
            $pubkeys = array_map(static fn (Article $article): ?string => $article->getPubkey(), $candidates);
            foreach ($eventRepository->findLatestMetadataByPubkeys(array_values(array_filter($pubkeys))) as $pubkey => $event) {
                $authorsMetadata[$pubkey] = UserMetadata::fromMetadataEvent($event)->toStdClass();
            }

            foreach ($candidates as $article) {
                $author = $authorsMetadata[$article->getPubkey()] ?? null;
                if ($author !== null && !$exclusionPolicy->shouldExclude($article, $author)) {
                    $articles[] = $article;
                }
            }
        }

        return ['articles' => $articles, 'authorsMetadata' => $authorsMetadata];
    }

    private function followsTab(
        ArticleRepository $articleRepository,
        EventRepository $eventRepository,
        RedisCacheService $redisCacheService,
        LoggerInterface $logger,
    ): Response {
        /** @var User|null $user */
        $user = $this->getUser();
        if (!$user) {
            return $this->render('home/tabs/_follows.html.twig', [
                'articles' => [],
                'authorsMetadata' => [],
                'isLoggedIn' => false,
            ]);
        }

        try {
            $pubkeyHex = (static function (string $npub): string { $npub = strtolower(trim($npub)); if (str_starts_with($npub, 'nostr:')) { $npub = substr($npub, 6); } return PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub'); })((string) ($user->getUserIdentifier()));
        } catch (\Throwable $e) {
            $logger->error('Failed to convert npub to hex for follows tab', ['error' => $e->getMessage()]);
            return $this->render('home/tabs/_follows.html.twig', [
                'articles' => [],
                'authorsMetadata' => [],
                'isLoggedIn' => true,
                'error' => 'Unable to process credentials',
            ]);
        }

        // ── 1. Resolve followed pubkeys from local DB ──
        $followedPubkeys = [];
        try {
            $followedPubkeys = $this->localFollowedPubkeys($eventRepository, $pubkeyHex);
        } catch (\Throwable $e) {
            $logger->error('Failed to load follows', ['error' => $e->getMessage()]);
        }

        if (empty($followedPubkeys)) {
            return $this->render('home/tabs/_follows.html.twig', [
                'articles' => [],
                'authorsMetadata' => [],
                'isLoggedIn' => true,
                'followCount' => 0,
            ]);
        }

        // ── 2. Query articles from local DB using indexed lookup ──
        $articles = $articleRepository->findLatestByPubkeys($followedPubkeys, 50);

        // ── 3. Batch-resolve author metadata from Redis cache ──
        $authorsMetadata = [];
        $authorPubkeys = array_unique(array_map(fn(Article $a) => $a->getPubkey(), $articles));
        if (!empty($authorPubkeys)) {
            $metadataMap = $redisCacheService->getMultipleMetadata($authorPubkeys, refreshOnMiss: false);
            foreach ($metadataMap as $pk => $metadata) {
                $authorsMetadata[$pk] = $metadata instanceof UserMetadata ? $metadata->toStdClass() : $metadata;
            }
        }

        return $this->render('home/tabs/_follows.html.twig', [
            'articles' => $articles,
            'authorsMetadata' => $authorsMetadata,
            'isLoggedIn' => true,
            'followCount' => count($followedPubkeys),
        ]);
    }

    private function interestsTab(
        ContentSearchService $contentSearch,
        UserProfileService $userProfileService,
        LoggerInterface $logger,
    ): Response {
        /** @var User|null $user */
        $user = $this->getUser();
        if (!$user) {
            return $this->render('home/tabs/_interests.html.twig', [
                'articles' => [],
                'isLoggedIn' => false,
            ]);
        }

        $interestTags = [];
        try {
            $pubkey = (static function (string $npub): string { $npub = strtolower(trim($npub)); if (str_starts_with($npub, 'nostr:')) { $npub = substr($npub, 6); } return PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub'); })((string) ($user->getUserIdentifier()));
            $interestTags = $userProfileService->getInterests($pubkey);
        } catch (\Throwable $e) {
            $logger->error('Failed to fetch interests for home tab', ['error' => $e->getMessage()]);
        }

        $articles = [];
        if (!empty($interestTags)) {
            $articles = $contentSearch->searchByTopics($interestTags, limit: 50);
        }

        return $this->render('home/tabs/_interests.html.twig', [
            'articles' => $articles,
            'isLoggedIn' => true,
            'interestTags' => $interestTags,
        ]);
    }


    private function discussedTab(
        ArticleRepository $articleRepository,
        RedisCacheService $redisCacheService,
        LatestArticlesExclusionPolicy $exclusionPolicy,
        UserMuteListService $userMuteListService,
    ): Response {
        // Resolve user-level mute list
        $userMutedPubkeys = [];
        /** @var User|null $user */
        $user = $this->getUser();
        if ($user) {
            try {
                $pubkeyHex = (static function (string $npub): string { $npub = strtolower(trim($npub)); if (str_starts_with($npub, 'nostr:')) { $npub = substr($npub, 6); } return PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub'); })((string) ($user->getUserIdentifier()));
                $userMutedPubkeys = $userMuteListService->getMutedPubkeys($pubkeyHex);
            } catch (\Throwable) {
                // Non-critical
            }
        }

        $excludedPubkeys = array_values(array_unique(array_merge(
            $exclusionPolicy->getAllExcludedPubkeys(),
            $userMutedPubkeys,
        )));

        $result = $articleRepository->findArticlesWithComments(50, $excludedPubkeys);
        $articles = $result['articles'];
        $commentCounts = $result['commentCounts'];

        // Batch-resolve author metadata
        $authorPubkeys = [];
        foreach ($articles as $article) {
            $pk = $article->getPubkey();
            if ($pk && PublicKey::fromHex(strtolower(trim((string) ($pk)))) !== null) {
                $authorPubkeys[] = $pk;
            }
        }
        $authorPubkeys = array_unique($authorPubkeys);
        $metaRaw = $redisCacheService->getMultipleMetadata($authorPubkeys, refreshOnMiss: false);
        $authorsMetadata = [];
        foreach ($metaRaw as $pk => $m) {
            $authorsMetadata[$pk] = $m instanceof UserMetadata ? $m->toStdClass() : $m;
        }

        return $this->render('home/tabs/_discussed.html.twig', [
            'articles' => $articles,
            'authorsMetadata' => $authorsMetadata,
            'commentCounts' => $commentCounts,
        ]);
    }

    /**
     * Media feed: non-NSFW media events (kinds 20, 21, 22, 34235, 34236) filtered
     * to followed pubkeys and interest hashtags, merged and deduplicated.
     */
    private function mediaTab(
        EventRepository $eventRepository,
        UserProfileService $userProfileService,
        MutedPubkeysService $mutedPubkeysService,
        UserMuteListService $userMuteListService,
        LoggerInterface $logger,
    ): Response {
        $mediaKinds = [20, 21, 22, 34235, 34236];
        $maxItems = 42;

        // ── Resolve excluded pubkeys (admin-level + user-level) ──
        $excludedPubkeys = $mutedPubkeysService->getMutedPubkeys();
        $pubkeyHex = null;
        /** @var User|null $user */
        $user = $this->getUser();
        if ($user) {
            try {
                $pubkeyHex = (static function (string $npub): string { $npub = strtolower(trim($npub)); if (str_starts_with($npub, 'nostr:')) { $npub = substr($npub, 6); } return PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub'); })((string) ($user->getUserIdentifier()));
                $userMutedPubkeys = $userMuteListService->getMutedPubkeys($pubkeyHex);
                $excludedPubkeys = array_values(array_unique(array_merge($excludedPubkeys, $userMutedPubkeys)));
            } catch (\Throwable) {
                // Non-critical
            }
        }

        // Deduplicate by event ID
        $mergedEvents = []; // id → Event entity

        // ── 1. Follows media ──
        if ($pubkeyHex) {
            try {
                $followedPubkeys = $this->localFollowedPubkeys($eventRepository, $pubkeyHex);

                if (!empty($followedPubkeys)) {
                    $filteredPubkeys = array_values(array_diff($followedPubkeys, $excludedPubkeys));
                    $followEvents = $eventRepository->findNonNSFWMediaEventsByPubkeys($filteredPubkeys, $mediaKinds, $maxItems);
                    foreach ($followEvents as $event) {
                        $mergedEvents[$event->getId()] = $event;
                    }
                }
            } catch (\Throwable $e) {
                $logger->error('Home media tab: failed to load follows media', ['error' => $e->getMessage()]);
            }
        }

        // ── 2. Interests media ──
        if ($pubkeyHex) {
            try {
                $interestTags = $userProfileService->getInterests($pubkeyHex);
                if (!empty($interestTags)) {
                    $interestEvents = $eventRepository->findMediaEventsByHashtags($interestTags, $mediaKinds, $excludedPubkeys, $maxItems * 2);
                    // Filter NSFW
                    $interestEvents = array_filter($interestEvents, fn($e) => !$e->isNSFW());
                    foreach ($interestEvents as $event) {
                        if (!isset($mergedEvents[$event->getId()])) {
                            $mergedEvents[$event->getId()] = $event;
                        }
                    }
                }
            } catch (\Throwable $e) {
                $logger->error('Home media tab: failed to load interests media', ['error' => $e->getMessage()]);
            }
        }

        // ── 3. Sort by created_at descending and limit ──
        $eventsArray = array_values($mergedEvents);
        usort($eventsArray, fn($a, $b) => $b->getCreatedAt() <=> $a->getCreatedAt());
        $eventsArray = array_slice($eventsArray, 0, $maxItems);

        // ── 4. Convert to stdClass for masonry template ──
        $mediaEvents = [];
        $nip19 = new NostrNip19Service();
        foreach ($eventsArray as $event) {
            $obj = new \stdClass();
            $obj->id = $event->getId();
            $obj->pubkey = $event->getPubkey();
            $obj->created_at = $event->getCreatedAt();
            $obj->kind = $event->getKind();
            $obj->tags = $event->getTags();
            $obj->content = $event->getContent();
            $obj->sig = $event->getSig();
            $obj->noteId = $nip19->encodeNote($event->getId());
            $mediaEvents[] = $obj;
        }

        return $this->render('home/tabs/_media.html.twig', [
            'mediaEvents' => $mediaEvents,
        ]);
    }

    /**
     * Preserve the persisted p-tag order and values; a missing list stays empty.
     */
    private function localFollowedPubkeys(EventRepository $eventRepository, string $pubkeyHex): array
    {
        $event = $eventRepository->findLatestByPubkeyAndKind($pubkeyHex, KindsEnum::FOLLOWS->value);
        $pubkeys = [];
        foreach ($event?->getTags() ?? [] as $tag) {
            if (is_array($tag) && ($tag[0] ?? '') === 'p' && isset($tag[1])) {
                $pubkeys[] = $tag[1];
            }
        }

        return $pubkeys;
    }
}
