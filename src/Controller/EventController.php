<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\EventWorkspace\EventPresentation;
use App\Entity\Article;
use App\Entity\Event as EventEntity;
use App\Enum\KindsEnum;
use App\Repository\ArticleRepository;
use App\Repository\EventRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\EventWorkspace\EventPresentationFactory;
use App\Service\EventWorkspace\EventPreviewAccessPolicy;
use App\Service\EventWorkspace\EventWorkspaceScopePolicy;
use App\Service\GenericEventProjector;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrLinkParser;
use App\Service\Nostr\RelayRegistry;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\Reader\ExactInteractionTarget;
use App\Service\Reader\HighlightPage;
use App\Service\Reader\HighlightSourceVisibility;
use App\Util\Nip10TagParser;
use App\Util\CommonMark\Converter;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;

use Exception;
use nostriphant\NIP19\Bech32;
use nostriphant\NIP19\Data;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

class EventController extends AbstractController
{
    public function __construct(
        private readonly \App\Service\ArticleEventProjector $articleEventProjector,
        private readonly ContentAuthorAccessPolicy $authorAccess,
    ) {}

    /**
     * Convert Event entity to stdClass object compatible with NostrClient responses
     */
    private function entityToObject(EventEntity $entity): \stdClass
    {
        $obj = new \stdClass();
        $obj->id = $entity->getId();
        $obj->kind = $entity->getKind();
        $obj->pubkey = $entity->getPubkey();
        $obj->content = $entity->getContent();
        $obj->created_at = $entity->getCreatedAt();
        $obj->tags = $entity->getTags();
        $obj->sig = $entity->getSig();
        return $obj;
    }

    /**
     * Resolve root OP for kind-1 notes via NIP-10 marked root e-tag.
     */
    private function resolveRootOpEvent(
        object $event,
        EventRepository $eventRepository,
    ): ?\stdClass {
        if ((int) ($event->kind ?? 0) !== KindsEnum::TEXT_NOTE->value) {
            return null;
        }

        if (!isset($event->tags) || !is_array($event->tags)) {
            return null;
        }

        $rootReference = Nip10TagParser::findRootReference($event->tags);
        if ($rootReference === null) {
            return null;
        }

        $rootEventId = $rootReference['eventId'];
        if ($rootEventId === ($event->id ?? '')) {
            return null;
        }

        $rootEntity = $eventRepository->findById($rootEventId);
        if ($rootEntity) {
            return $this->entityToObject($rootEntity);
        }

        return null;
    }

    private function localUnavailable(?string $identifier): Response
    {
        $response = $this->render('event/local_unavailable.html.twig', ['identifier' => $identifier]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    private function classifyPublicationTarget(array $tags): string
    {
        $hasArticleReference = false;

        foreach ($tags as $tag) {
            if (!is_array($tag) || ($tag[0] ?? null) !== 'a' || !isset($tag[1]) || !is_string($tag[1])) {
                continue;
            }

            $parts = explode(':', $tag[1], 2);
            $kind = isset($parts[0]) ? (int)$parts[0] : 0;

            if ($kind === KindsEnum::PUBLICATION_INDEX->value) {
                return 'magazine';
            }

            if (
                $kind === KindsEnum::LONGFORM->value
                || $kind === KindsEnum::LONGFORM_DRAFT->value
                || $kind === KindsEnum::PUBLICATION_CONTENT->value
                || $kind === KindsEnum::WIKI->value
            ) {
                $hasArticleReference = true;
            }
        }

        return $hasArticleReference ? 'reading_list' : 'unknown';
    }

    private function findDTag(array $tags): ?string
    {
        foreach ($tags as $tag) {
            if (!is_array($tag) || ($tag[0] ?? null) !== 'd' || !isset($tag[1]) || !is_string($tag[1])) {
                continue;
            }

            $slug = trim($tag[1]);
            if ($slug !== '') {
                return $slug;
            }
        }

        return null;
    }

    private function redirectPublicationIndexIfNeeded(object $event, LoggerInterface $logger): ?Response
    {
        $kind = (int) ($event->kind ?? 0);
        $tags = $event->tags ?? null;

        if ($kind !== KindsEnum::PUBLICATION_INDEX->value || !is_array($tags)) {
            return null;
        }

        $slug = $this->findDTag($tags);
        if ($slug === null) {
            return null;
        }

        $classification = $this->classifyPublicationTarget($tags);
        if ($classification === 'magazine') {
            $logger->info('Redirecting publication index to magazine page', ['slug' => $slug]);

            return $this->redirectToRoute('magazine-index', ['mag' => $slug]);
        }

        if ($classification !== 'reading_list') {
            return null;
        }

        $pubkey = (string) ($event->pubkey ?? '');
        if ($pubkey === '') {
            return null;
        }

        try {
            $npub = (static function (string $pubkey): string { return PublicKey::fromHex(strtolower(trim($pubkey)))?->toBech32() ?? throw new \InvalidArgumentException('Not a valid hex pubkey'); })((string) ($pubkey));
        } catch (\Throwable $e) {
            $logger->warning('Failed to redirect publication index to reading list due to invalid pubkey', [
                'pubkey' => $pubkey,
                'slug' => $slug,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $logger->info('Redirecting publication index to reading list page', [
            'npub' => $npub,
            'slug' => $slug,
        ]);

        return $this->redirectToRoute('reading-list', [
            'npub' => $npub,
            'slug' => $slug,
        ]);
    }

    private function isArticleKind(int $kind): bool
    {
        return $kind === KindsEnum::LONGFORM->value || $kind === KindsEnum::LONGFORM_DRAFT->value;
    }

    /** A note with an explicit community/group scope is outside this slice. */
    private function hasUnsupportedNoteScope(array $tags): bool
    {
        foreach ($tags as $tag) {
            if (!is_array($tag)) {
                continue;
            }
            if (in_array($tag[0] ?? null, ['h', 'A'], true)) {
                return true;
            }
            if (($tag[0] ?? null) === 'a') {
                $coordinate = $tag[1] ?? null;
                if (!is_string($coordinate)) {
                    return true;
                }
                $parts = explode(':', $coordinate, 3);
                if (count($parts) !== 3
                    || !ctype_digit($parts[0])
                    || preg_match('/^[0-9a-f]{64}$/iD', $parts[1]) !== 1
                    || (int) $parts[0] === 34550) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Unmarked e tags may be positional NIP-10 roots/replies. Only an
     * unambiguous standard-slot mention can enter the generic note slice.
     */
    private function hasUnsupportedNoteThread(array $tags): bool
    {
        foreach ($tags as $tag) {
            if (!is_array($tag) || ($tag[0] ?? null) !== 'e') {
                continue;
            }
            $id = $tag[1] ?? null;
            $relay = $tag[2] ?? null;
            $marker = $tag[3] ?? null;
            if (!is_string($id) || preg_match('/^[0-9a-f]{64}$/iD', $id) !== 1
                || !is_string($relay) || ($relay !== '' && !Nip10TagParser::isWebSocketSchemeCandidate($relay))
                || !is_string($marker) || strtolower($marker) !== 'mention') {
                return true;
            }
        }

        return false;
    }

    private function npubFromPubkey(string $pubkey): string
    {
        return PublicKey::fromHex(strtolower(trim($pubkey)))?->toBech32()
            ?? throw new \InvalidArgumentException('Not a valid hex pubkey');
    }

    private function redirectArticleIfProjected(
        int $kind,
        string $pubkey,
        string $identifier,
        ?ArticleRepository $articleRepository,
        LoggerInterface $logger,
    ): ?Response {
        if (!$this->isArticleKind($kind)) {
            return null;
        }

        if ($articleRepository === null) {
            throw new \LogicException('Article repository is unavailable.');
        }
        $articleEntity = $articleRepository->findOneBy(['slug' => $identifier, 'pubkey' => $pubkey]);

        if (!$articleEntity) {
            return null;
        }

        $logger->info('Redirecting to article', ['identifier' => $identifier]);

        return $this->redirectToRoute('author-article-slug', [
            'npub' => $this->npubFromPubkey($pubkey),
            'slug' => $identifier,
        ]);
    }

    private function redirectToPublicArticle(string $pubkey, string $identifier, ?string $source = null): Response
    {
        $parameters = ['npub' => $this->npubFromPubkey($pubkey)];
        if ($identifier !== '') {
            $parameters['slug'] = $identifier;
        }
        if ($source !== null) {
            $parameters['source'] = $source;
        }

        return $this->redirectToRoute($identifier === '' ? 'author-article-empty' : 'author-article-slug', $parameters);
    }

    /** @param list<Article> $projections All locally stored copies of this exact revision. */
    private function redirectExactArticle(
        string $eventId,
        ?EventEntity $event,
        array $projections,
        ?EventPreviewAccessPolicy $access,
        ?NostrEventVerifier $verifier,
    ): Response {
        $first = $projections[0] ?? null;
        $pubkey = $event?->getPubkey() ?? $first?->getPubkey();
        $identifier = $event !== null ? $event->getSignedIdentifier() : $first?->getSlug();
        if ($access === null || $pubkey === null || preg_match('/^[a-f0-9]{64}$/D', $pubkey) !== 1 || $identifier === null) {
            throw new NotFoundHttpException('Event not found');
        }

        if ($event !== null) {
            $tags = $event->getTags();
            if ($event->getId() !== $eventId || EventWorkspaceScopePolicy::isScoped($tags)
                || EventPresentation::hasSensitiveTagEvidence($tags) || !$access->isReadable($event)
                || ($projections === [] && in_array('-', array_column($tags, 0), true))) {
                throw new NotFoundHttpException('Event not found');
            }
        }

        foreach ($projections as $article) {
            $raw = $article->getRaw();
            $tags = $raw['tags'] ?? null;
            if ($article->getEventId() !== $eventId || !is_array($tags) || EventWorkspaceScopePolicy::isScoped($tags)
                || EventPresentation::hasSensitiveTagEvidence($tags) || !$access->isArticleReadable($article, $pubkey, $identifier)
                || ($event !== null && $article->getCreatedAt()?->getTimestamp() !== $event->getCreatedAt())) {
                throw new NotFoundHttpException('Event not found');
            }
            if ($event === null) {
                // Article projections may predate the Event table. Bind their
                // local policy fields to the signed revision before redirecting.
                if (($raw['id'] ?? null) !== $eventId || ($raw['pubkey'] ?? null) !== $pubkey
                    || ($raw['kind'] ?? null) !== KindsEnum::LONGFORM->value
                    || ($raw['created_at'] ?? null) !== $article->getCreatedAt()?->getTimestamp()) {
                    throw new NotFoundHttpException('Event not found');
                }
                try {
                    $verified = $verifier !== null && $verifier->verify($verifier->fromArray($raw));
                } catch (\Throwable) {
                    $verified = false;
                }
                if (!$verified) {
                    throw new NotFoundHttpException('Event not found');
                }
            }
        }

        $response = $this->redirectToPublicArticle($pubkey, $identifier);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        return $response;
    }

    private function redirectCurationIfNeeded(
        int $kind,
        string $pubkey,
        string $identifier,
        LoggerInterface $logger,
    ): ?Response {
        $curationKinds = [
            KindsEnum::CURATION_SET->value,
            KindsEnum::CURATION_VIDEOS->value,
            KindsEnum::CURATION_PICTURES->value,
        ];

        if (!in_array($kind, $curationKinds, true)) {
            return null;
        }

        $npub = $this->npubFromPubkey($pubkey);
        $logger->info('Redirecting to curation set', [
            'kind' => $kind,
            'npub' => $npub,
            'slug' => $identifier,
        ]);

        return $this->redirectToRoute('curation-set', [
            'npub' => $npub,
            'kind' => $kind,
            'slug' => $identifier,
        ]);
    }

    private function renderEventResponse(
        object $event,
        string $nevent,
        \Symfony\Component\HttpFoundation\Request $request,
        RedisCacheService $redisCacheService,
        NostrLinkParser $nostrLinkParser,
        LoggerInterface $logger,
        EventRepository $eventRepository,
        ?EventEntity $localEvent,
        ?EventPreviewAccessPolicy $previewAccess,
        ?EventPresentationFactory $presentations,
        ?HighlightSourceVisibility $highlightSources,
        ?Converter $converter,
        ?string $relayHint,
    ): Response {
        $this->authorAccess->assertReadable($event->pubkey);
        $publicationRedirect = $this->redirectPublicationIndexIfNeeded($event, $logger);
        if ($publicationRedirect instanceof Response) {
            return $publicationRedirect;
        }

        // Only an already-local public note without an ambiguous thread
        // is in this slice. Sensitive content and all other kinds retain their
        // existing rendering until they have an explicit page policy.
        $presentation = null;
        if ($localEvent !== null
            && $localEvent->getKind() === KindsEnum::TEXT_NOTE->value
            && !$this->hasUnsupportedNoteThread($localEvent->getTags())
            && !$this->hasUnsupportedNoteScope($localEvent->getTags())
            && !EventPresentation::hasSensitiveTagEvidence($localEvent->getTags())) {
            if ($previewAccess === null || $presentations === null) {
                throw new \LogicException('Event page preview services are unavailable.');
            }
            if (!$previewAccess->isReadable($localEvent)) {
                throw new NotFoundHttpException('Event not found');
            }
            $presentation = $presentations->fromAuthorizedEvent($localEvent);
        }

        $isMedia = ExactInteractionTarget::isMediaKind((int) $event->kind);
        if ($isMedia && ($localEvent === null || $previewAccess === null || !ExactInteractionTarget::canReadMedia($localEvent, $previewAccess))) {
            throw new NotFoundHttpException('Event not found');
        }
        $interactiveMedia = $isMedia && ExactInteractionTarget::allowsMediaActions($localEvent);
        $mediaCoordinate = $isMedia ? ExactInteractionTarget::videoCoordinate($localEvent) : null;
        $loadDiscussion = $request->query->get('discussion') === '1';
        if ($loadDiscussion && $request->headers->get('Turbo-Frame') === 'event-discussion') {
            return $this->discussionFrame($event, $nevent, $isMedia ? $relayHint : null, $redisCacheService, $converter, $mediaCoordinate);
        }

        $nostrLinks = [];
        if (isset($event->content)) {
            $nostrLinks = $nostrLinkParser->parseLinks($event->content);
            $logger->info('Parsed Nostr links from content', ['count' => count($nostrLinks)]);
        }

        $authorMetadata = $redisCacheService->getMetadata($event->pubkey, false);

        $opEvent = $this->resolveRootOpEvent(
            $event,
            $eventRepository,
        );
        $hasHighlightOp = $opEvent !== null && (int) $opEvent->kind === KindsEnum::HIGHLIGHTS->value;
        if ($hasHighlightOp) {
            if ($highlightSources === null) {
                throw new \LogicException('Highlight source visibility service is unavailable.');
            }
            if (!$highlightSources->isSourceAvailable(is_array($opEvent->tags ?? null) ? $opEvent->tags : [])) {
                $opEvent = null;
            }
        }
        $opAuthorMetadata = $opEvent ? $redisCacheService->getMetadata($opEvent->pubkey, false) : null;

        $followPackProfiles = [];
        if (isset($event->kind) && $event->kind == 39089 && isset($event->tags)) {
            $pubkeys = [];
            foreach ($event->tags as $tag) {
                if (is_array($tag) && $tag[0] === 'p' && isset($tag[1])) {
                    $pubkeys[] = $tag[1];
                }
            }
            if (!empty($pubkeys)) {
                $logger->info('Batch fetching follow pack profiles', ['count' => count($pubkeys)]);
                $metadataMap = $redisCacheService->getMultipleMetadata($pubkeys, false);
                $followPackProfiles = array_map(fn($metadata) => $metadata->toStdClass(), $metadataMap);
            }
        }

        $render = fn (): Response => $this->render('event/index.html.twig', [
            'event' => $event,
            'author' => $authorMetadata,
            'opEvent' => $opEvent,
            'opAuthor' => $opAuthorMetadata,
            'nostrLinks' => $nostrLinks,
            'followPackProfiles' => $followPackProfiles,
            'eventPresentation' => $presentation,
            'hasHighlightOp' => $hasHighlightOp,
            'isMedia' => $isMedia,
            'interactiveMedia' => $interactiveMedia,
            'relayHint' => $isMedia ? $relayHint : null,
            'mediaCoordinate' => $mediaCoordinate,
            'loadDiscussion' => $loadDiscussion,
        ]);
        // Keep nested metadata and body conversion local as well as the
        // controller's own lookups. The nullable argument preserves direct
        // controller callers; Symfony supplies the converter for HTTP routes.
        $response = $converter === null
            ? $render()
            : $redisCacheService->withLocalMetadataOnly(
                fn (): Response => $converter->withLocalRendering($render),
            );

        $responseContent = $response->getContent();
        $hasEmbeddedHighlight = is_string($responseContent) && str_contains($responseContent, 'data-highlight-embed');
        if ($loadDiscussion || $isMedia || $presentation !== null || $hasHighlightOp || $hasEmbeddedHighlight) {
            // Mutes are viewer-specific; a shared cache must not bypass policy.
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');
            return $response;
        }

        $response->setPublic();
        $response->setMaxAge(300);
        $response->setSharedMaxAge(300);
        $response->setEtag(md5($nevent . ($event->created_at ?? '') . ($event->content ?? '')));
        $response->setLastModified(new \DateTime('@' . ($event->created_at ?? time())));
        $response->isNotModified($request);

        return $response;
    }

    private function discussionFrame(
        object $event,
        string $nevent,
        ?string $relayHint,
        RedisCacheService $metadata,
        ?Converter $converter,
        ?string $mediaCoordinate = null,
    ): Response {
        $render = fn (): Response => $this->render('event/_thread.html.twig', [
            'event' => $event, 'nevent' => $nevent, 'relayHint' => $relayHint,
            'threadOnly' => true, 'loadDiscussion' => true, 'mediaCoordinate' => $mediaCoordinate,
        ]);
        $response = $converter === null ? $render() : $metadata->withLocalMetadataOnly(
            fn (): Response => $converter->withLocalRendering($render),
        );
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function renderHighlight(
        EventEntity $event,
        \Symfony\Component\HttpFoundation\Request $request,
        string $nevent,
        HighlightPage $page,
        HighlightSourceVisibility $sources,
        RedisCacheService $metadata,
        ?Converter $converter,
        ?string $relayHint,
    ): Response {
        if (!$page->canRead($event)) {
            throw $this->createNotFoundException();
        }

        $tags = $event->getTags();
        $source = $sources->readableEventSource($tags);
        if ($source === null && $sources->isAnonymous()) {
            throw $this->createNotFoundException();
        }

        $context = $comment = $warning = $externalUrl = null;
        $hasNostrSource = false;
        foreach ($tags as $tag) {
            if (!is_array($tag) || !is_string($tag[1] ?? null) || trim($tag[1]) === '') {
                continue;
            }
            match ($tag[0] ?? null) {
                'context' => $context ??= $tag[1],
                'comment' => $comment ??= $tag[1],
                'content-warning' => $warning ??= $tag[1],
                'a', 'A', 'e' => $hasNostrSource = true,
                'r' => ($tag[2] ?? null) !== 'mention' && filter_var($tag[1], FILTER_VALIDATE_URL) !== false
                    && in_array(strtolower((string) parse_url($tag[1], PHP_URL_SCHEME)), ['http', 'https'], true)
                    ? $externalUrl ??= $tag[1]
                    : null,
                default => null,
            };
        }

        $sensitive = EventPresentation::hasSensitiveTagEvidence($tags);
        $interactive = $source !== null && !$sensitive;
        $loadDiscussion = $request->query->get('discussion') === '1';
        if ($loadDiscussion && $request->headers->get('Turbo-Frame') === 'event-discussion') {
            if (!$interactive) {
                throw $this->createNotFoundException();
            }
            return $this->discussionFrame($this->entityToObject($event), $nevent, $relayHint, $metadata, $converter);
        }
        $render = fn (): Response => $this->render('pages/highlight.html.twig', [
            'event' => $this->entityToObject($event),
            'author' => $metadata->getMetadata($event->getPubkey(), false),
            'source' => $source,
            'externalUrl' => $hasNostrSource ? null : $externalUrl,
            'context' => $source !== null ? $context : null,
            'comment' => $comment,
            'warning' => $warning,
            'sensitive' => $sensitive,
            'interactive' => $interactive,
            'loadDiscussion' => $loadDiscussion,
            'nevent' => $nevent,
            'relayHint' => $relayHint,
        ]);
        $response = $converter === null ? $render() : $metadata->withLocalMetadataOnly(
            fn (): Response => $converter->withLocalRendering($render),
        );
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * @throws Exception
     */
    #[Route('/e/{nevent}', name: 'nevent', requirements: ['nevent' => '^(nevent|note|naddr|nprofile)1.*'])]
    public function index($nevent, \Symfony\Component\HttpFoundation\Request $request,
                          RedisCacheService $redisCacheService, NostrLinkParser $nostrLinkParser,
                          LoggerInterface $logger, EventRepository $eventRepository,
                          MessageBusInterface $messageBus, NostrClient $nostrClient,
                          GenericEventProjector $genericEventProjector,
                          \App\Service\Nostr\UserRelayListService $userRelayListService,
                          ?EventPreviewAccessPolicy $previewAccess = null,
                          ?EventPresentationFactory $presentations = null,
                          ?HighlightSourceVisibility $highlightSources = null,
                          ?Converter $converter = null,
                          ?ArticleRepository $articleRepository = null,
                          ?HighlightPage $highlightPage = null,
                          ?RelayRegistry $relayRegistry = null,
                          ?NostrEventVerifier $eventVerifier = null): Response
    {
        $logger->info('Accessing event page', ['nevent' => $nevent]);

        try {
            // Decode nevent - nevent1... is a NIP-19 encoded event identifier
            $decoded = new Bech32($nevent);
            $logger->info('Decoded event', ['decoded' => json_encode($decoded)]);

            // Get the event using the event ID
            /** @var Data $data */
            $data = $decoded->data;
            $logger->info('Event data', ['data' => json_encode($data)]);

            $authorPubkey = $data->pubkey ?? $data->author ?? null;
            if (is_string($authorPubkey) && $authorPubkey !== '') {
                $this->authorAccess->assertReadable($authorPubkey);
            }

            // Sort which event type this is using $data->type
            switch ($decoded->type) {
                case 'note':
                case 'nevent':
                    $eventId = $decoded->type === 'note' ? $data->data : $data->id;
                    if (!is_string($eventId) || preg_match('/^[0-9a-f]{64}$/iD', $eventId) !== 1) {
                        throw new NotFoundHttpException('Invalid event identifier');
                    }
                    $eventId = strtolower($eventId);
                    $logger->info('Looking up exact event in database', ['eventId' => $eventId]);

                    $dbEvent = $eventRepository->findById($eventId) ?? $highlightPage?->findProjection($eventId);
                    if ($dbEvent?->getKind() === KindsEnum::LONGFORM_DRAFT->value) {
                        throw new NotFoundHttpException('Event not found');
                    }
                    if ($dbEvent === null || $dbEvent->getKind() === KindsEnum::LONGFORM->value) {
                        $projections = $articleRepository?->findHighlightSourcesByEventIds([$eventId])[$eventId] ?? [];
                        if ($dbEvent === null && $projections !== [] && $projections[0]->getKind() !== KindsEnum::LONGFORM) {
                            return $this->localUnavailable(null);
                        }
                        if ($dbEvent !== null || $projections !== []) {
                            if ($articleRepository === null) {
                                throw new \LogicException('Article repository is unavailable.');
                            }
                            return $this->redirectExactArticle($eventId, $dbEvent, $projections, $previewAccess, $eventVerifier);
                        }
                    }
                    if (!$dbEvent) {
                        $kindHint = $data->kind ?? null;
                        $canFetch = $kindHint !== KindsEnum::LONGFORM_DRAFT->value
                            && ($previewAccess?->canFetchExactReference($eventId, $data->author ?? null, $kindHint) ?? true);

                        return $this->localUnavailable($canFetch ? $nevent : null);
                    }
                    if ($dbEvent->getKind() === KindsEnum::HIGHLIGHTS->value) {
                        if ($highlightPage === null || $highlightSources === null) {
                            throw new \LogicException('Highlight page services are unavailable.');
                        }

                        return $this->renderHighlight(
                            $dbEvent, $request, $nevent, $highlightPage, $highlightSources, $redisCacheService, $converter,
                            $relayRegistry?->getProjectRelay(),
                        );
                    }
                    $logger->info('Event found in database', ['eventId' => $eventId]);
                    $event = $this->entityToObject($dbEvent);
                    break;

                case 'nprofile':
                    // Redirect to author profile if it's a profile identifier
                    $logger->info('Redirecting to author profile', ['pubkey' => $data->pubkey]);
                    return $this->redirectToRoute('author-redirect', ['pubkey' => $data->pubkey]);

                case 'naddr':
                    // Handle naddr (parameterized replaceable event) - check DB first
                    $naddrKind = (int) ($data->kind ?? 0);
                    $naddrPubkey = (string) ($data->pubkey ?? '');
                    $naddrIdentifier = (string) ($data->identifier ?? '');
                    $logger->info('Looking up naddr in database', [
                        'kind' => $naddrKind,
                        'pubkey' => $naddrPubkey,
                        'identifier' => $naddrIdentifier,
                    ]);

                    // Preserve the established specialist routes.
                    if ($naddrKind === KindsEnum::LONGFORM->value && $naddrPubkey !== '') {
                        try {
                            return $this->redirectToPublicArticle($naddrPubkey, $naddrIdentifier, !empty($data->relays) ? $nevent : null);
                        } catch (\Throwable $e) {
                            $logger->warning('Failed to canonicalize long-form naddr to article route', [
                                'pubkey' => $naddrPubkey,
                                'identifier' => $naddrIdentifier,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }

                    if ($naddrKind === KindsEnum::PUBLICATION_CONTENT->value && $naddrPubkey !== '') {
                        return $this->redirectToRoute('chapter', ['naddr' => $nevent]);
                    }

                    // Fast path for article drafts: check Article table first and redirect
                    // directly when a proper article projection already exists.
                    if ($this->isArticleKind($naddrKind)) {
                        $articleRedirect = $this->redirectArticleIfProjected(
                            $naddrKind,
                            $naddrPubkey,
                            $naddrIdentifier,
                            $articleRepository,
                            $logger,
                        );
                        if ($articleRedirect instanceof Response) {
                            return $articleRedirect;
                        }
                    }

                    $dbEvent = $eventRepository->findByNaddr($naddrKind, $naddrPubkey, $naddrIdentifier);
                    if ($dbEvent) {
                        if ($dbEvent->getKind() === KindsEnum::HIGHLIGHTS->value) {
                            throw $this->createNotFoundException();
                        }
                        $logger->info('Event found in database', [
                            'eventId' => $dbEvent->getId(),
                            'kind' => $naddrKind,
                        ]);
                        $event = $this->entityToObject($dbEvent);
                        // A missing projection cannot establish draft ownership
                        // or long-form entitlement. Never expose the raw event
                        // merely because read-time projection is now disabled.
                        if ($this->isArticleKind($naddrKind)) {
                            throw new NotFoundHttpException('Event not found');
                        }

                        $curationRedirect = $this->redirectCurationIfNeeded($naddrKind, $naddrPubkey, $naddrIdentifier, $logger);
                        if ($curationRedirect instanceof Response) {
                            return $curationRedirect;
                        }

                        return $this->renderEventResponse(
                            $event,
                            $nevent,
                            $request,
                            $redisCacheService,
                            $nostrLinkParser,
                            $logger,
                            $eventRepository,
                            $dbEvent,
                            $previewAccess,
                            $presentations,
                            $highlightSources,
                            $converter,
                            $relayRegistry?->getProjectRelay(),
                        );
                    }

                    $canFetch = $naddrKind !== KindsEnum::LONGFORM_DRAFT->value
                        && ($previewAccess?->canFetchAddress($naddrKind, $naddrPubkey, $naddrIdentifier) ?? true);

                    return $this->localUnavailable($canFetch ? $nevent : null);

                default:
                    $logger->error('Unsupported event type', ['type' => $decoded->type]);
                    throw new NotFoundHttpException('Unsupported event type: ' . $decoded->type);
            }

            if (!$event) {
                $logger->warning('Event not found', ['data' => $data]);
                throw new NotFoundHttpException('Event not found');
            }

            return $this->renderEventResponse(
                $event,
                $nevent,
                $request,
                $redisCacheService,
                $nostrLinkParser,
                $logger,
                $eventRepository,
                $dbEvent ?? null,
                $previewAccess,
                $presentations,
                $highlightSources,
                $converter,
                $relayRegistry?->getProjectRelay(),
            );

        } catch (Exception $e) {
            $logger->error('Error processing event', ['error' => $e->getMessage()]);
            throw $e;
        }
    }
}
