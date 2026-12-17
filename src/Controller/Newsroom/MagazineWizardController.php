<?php

declare(strict_types=1);

namespace App\Controller\Newsroom;

use App\Dto\CategoryDraft;
use App\Dto\MagazineDraft;
use App\Repository\EventRepository;
use App\Service\Magazine\RootArticleTagPreserver;
use App\Enum\KindsEnum;
use App\Form\CategoryArticlesType;
use App\Form\MagazineCategoriesType;
use App\Form\MagazineSetupType;
use App\Service\Graph\EventIngestionListener;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\PublicationSubdomainService;
use App\Service\ReadingListManager;
use App\Service\UserRolePromoter;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use App\Service\Nostr\NostrKeyService;
use App\Service\Nostr\NostrNip19Service;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Magazine Wizard Controller
 *
 * Handles the multi-step creation and editing of magazines.
 * Steps: 1) Setup  2) Categories  3) Articles  4) Review & Sign  5) Subdomain  6) Done
 * Magazines are hierarchical structures: Magazine -> Categories -> Articles
 * All represented as Nostr kind 30040 events with coordinate references.
 */
class MagazineWizardController extends AbstractController
{
    private const SESSION_KEY = 'mag_wizard';

    public function __construct(
        private readonly ReadingListManager $readingListManager,
        private readonly PublicationSubdomainService $subdomainService,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Step 1: Magazine metadata (title, summary, image, language, tags)
     */
    #[Route('/magazine/wizard/setup', name: 'mag_wizard_setup')]
    public function setup(Request $request): Response
    {
        $draft = $this->getDraft($request);
        $isNewDraft = !$draft;
        if (!$draft) {
            $draft = new MagazineDraft();
        }

        $form = $this->createForm(MagazineSetupType::class, $draft, [
            'is_admin' => $this->isGranted('ROLE_ADMIN'),
        ]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $draft = $form->getData();
            // Slug generation with a short random suffix
            if (!$draft->slug) {
                $draft->slug = $this->slugifyWithRandom($draft->title);
            }

            $this->saveDraft($request, $draft);
            return $this->redirectToRoute('mag_wizard_categories');
        }

        return $this->render('magazine/magazine_setup.html.twig', [
            'form' => $form->createView(),
            'draft' => $draft,
            'isNewDraft' => $isNewDraft,
            'skipSubdomain' => $this->hasActiveSubdomainSubscription(),
        ]);
    }

    /**
     * Step 2: Categories — add, reorder, choose from existing lists
     */
    #[Route('/magazine/wizard/categories', name: 'mag_wizard_categories')]
    public function categories(Request $request, EntityManagerInterface $entityManager): Response
    {
        $draft = $this->getDraft($request);
        if (!$draft) {
            return $this->redirectToRoute('mag_wizard_setup');
        }

        // Ensure at least one empty category for new magazines
        if (empty($draft->categories)) {
            $draft->categories = [new CategoryDraft()];
        }

        // Fetch user's existing reading lists for the dropdown
        $userLists = $this->readingListManager->getUserReadingLists();

        $form = $this->createForm(MagazineCategoriesType::class, $draft, [
            'user_lists' => $userLists,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $draft = $form->getData();

            // Filter out completely empty categories
            $draft->categories = array_values(array_filter($draft->categories, function ($cat) {
                return !$cat->isEmpty();
            }));

            // Require at least one category
            if (empty($draft->categories)) {
                $this->addFlash('error', 'Please add at least one category for your magazine.');

                // Re-seed with one empty category so the form renders an entry
                $draft->categories = [new CategoryDraft()];
                $this->saveDraft($request, $draft);

                return $this->redirectToRoute('mag_wizard_categories');
            }

            // Process categories: either existing lists or new ones
            foreach ($draft->categories as $cat) {
                if ($cat->existingListCoordinate && $cat->existingListCoordinate !== '') {
                    $this->loadExistingListMetadata($cat, $entityManager);
                } else {
                    if (!$cat->slug) {
                        $cat->slug = $this->slugifyWithRandom($cat->title);
                    }
                }
            }

            $this->saveDraft($request, $draft);
            return $this->redirectToRoute('mag_wizard_articles');
        }

        return $this->render('magazine/magazine_categories.html.twig', [
            'form' => $form->createView(),
            'draft' => $draft,
            'skipSubdomain' => $this->hasActiveSubdomainSubscription(),
        ]);
    }

    #[Route('/magazine/wizard/articles', name: 'mag_wizard_articles')]
    public function articles(Request $request): Response
    {
        $draft = $this->getDraft($request);
        if (!$draft) {
            return $this->redirectToRoute('mag_wizard_setup');
        }

        // Filter out categories that reference existing lists (they already have articles)
        // Use array_values to reindex so form field indices are sequential (0, 1, 2...)
        $editableCategories = array_values(array_filter($draft->categories, fn($cat) => !$cat->isExistingList()));

        // If all categories are existing lists, skip to review
        if (empty($editableCategories)) {
            return $this->redirectToRoute('mag_wizard_review');
        }

        // Build a form as a collection of CategoryArticlesType for editable categories only
        $formBuilder = $this->createFormBuilder(['categories' => $editableCategories]);
        $formBuilder->add('categories', CollectionType::class, [
            'entry_type' => CategoryArticlesType::class,
            'allow_add' => false,
            'allow_delete' => false,
            'by_reference' => false,
            'label' => false,
        ]);
        $form = $formBuilder->getForm();
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            // Merge the edited categories back into the draft
            $formData = $form->getData();
            $editedCats = $formData['categories'] ?? [];

            // Normalize article coordinates (convert naddr to coordinate format)
            foreach ($editedCats as $cat) {
                if ($cat instanceof CategoryDraft && is_array($cat->articles)) {
                    $normalizedArticles = [];
                    foreach ($cat->articles as $article) {
                        if (!is_string($article) || $article === '') {
                            continue;
                        }

                        $normalized = $this->parseNaddr($article);
                        if ($normalized !== null && $normalized !== '') {
                            $normalizedArticles[] = $normalized;
                        }
                    }
                    $cat->articles = $normalizedArticles;
                }
            }

            // Replace editable categories in draft with edited versions
            $editedIndex = 0;
            foreach ($draft->categories as $i => $cat) {
                if (!$cat->isExistingList()) {
                    if (isset($editedCats[$editedIndex])) {
                        $draft->categories[$i] = $editedCats[$editedIndex];
                    }
                    $editedIndex++;
                }
            }

            $this->saveDraft($request, $draft);
            return $this->redirectToRoute('mag_wizard_review');
        } elseif ($form->isSubmitted() && !$form->isValid()) {
            // Add flash message for debugging
            $this->addFlash('error', 'Form validation failed. Please check the fields above.');
        }

        return $this->render('magazine/magazine_articles.html.twig', [
            'form' => $form->createView(),
            'hasExistingLists' => count($editableCategories) < count($draft->categories),
            'skipSubdomain' => $this->hasActiveSubdomainSubscription(),
        ]);
    }

    #[Route('/magazine/wizard/review', name: 'mag_wizard_review')]
    public function review(Request $request, EventRepository $events): Response
    {
        $draft = $this->getDraft($request);
        if (!$draft) {
            return $this->redirectToRoute('mag_wizard_setup');
        }

        // Build event skeletons (without pubkey/sig/id); created_at client can adjust
        // Only for NEW categories (not existing lists)

        // Resolve zap split npub to hex (admin-only feature)
        $zapSplitHex = null;
        if ($draft->zapSplitNpub) {
            try {
                $zapSplitHex = (static function (string $npub): string { $npub = strtolower(trim($npub)); if (str_starts_with($npub, 'nostr:')) { $npub = substr($npub, 6); } return PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub'); })((string) ($draft->zapSplitNpub));
            } catch (\Throwable $e) {
                $zapSplitHex = null;
            }
        }

        $categoryEvents = [];
        $magazineAuthorPubkeys = [];
        foreach ($draft->categories as $cat) {
            // Skip existing lists - they don't need new events
            if ($cat->isExistingList()) {
                continue;
            }

            $tags = [];
            $tags[] = ['d', $cat->slug];
            $tags[] = ['type', 'magazine'];
            $tags[] = ['alt', 'This is a publication viewable on Decent Newsroom at decentnewsroom.com'];
            if ($cat->title) { $tags[] = ['title', $cat->title]; }
            if ($cat->summary) { $tags[] = ['summary', $cat->summary]; }
            if ($cat->image) { $tags[] = ['image', $cat->image]; }
            foreach ($cat->tags as $t) { $tags[] = ['t', $t]; }
            foreach ($cat->articles as $a) {
                if (is_string($a) && $a !== '') { $tags[] = ['a', $a]; }
            }
            if ($zapSplitHex) {
                $tags[] = ['zap', $zapSplitHex, '', '100'];
            }
            // Featured-author 'p' tags derived from the category's article coordinates.
            $categoryAuthors = $this->extractArticleAuthorPubkeys($cat->articles);
            foreach ($categoryAuthors as $authorPubkey) {
                $tags[] = ['p', $authorPubkey];
                if (!in_array($authorPubkey, $magazineAuthorPubkeys, true)) {
                    $magazineAuthorPubkeys[] = $authorPubkey;
                }
            }
            $categoryEvents[] = [
                'kind' => 30040,
                'created_at' => time(),
                'tags' => $tags,
                'content' => '',
            ];
        }

        // Determine current user's pubkey (hex) from their npub (user identifier)
        $pubkeyHex = null;
        $user = $this->getUser();
        if ($user && method_exists($user, 'getUserIdentifier')) {
            try {
                $key = new NostrKeyService();
                $pubkeyHex = $key->convertToHex($user->getUserIdentifier());
            } catch (\Throwable $e) {
                $pubkeyHex = null;
            }
        }

        $magTags = [];
        $magTags[] = ['d', $draft->slug];
        $magTags[] = ['type', 'magazine'];
        $magTags[] = ['alt', 'This is a publication viewable on Decent Newsroom at decentnewsroom.com'];
        if ($draft->title) { $magTags[] = ['title', $draft->title]; }
        if ($draft->summary) { $magTags[] = ['summary', $draft->summary]; }
        if ($draft->imageUrl) { $magTags[] = ['image', $draft->imageUrl]; }
        if ($draft->author) { $magTags[] = ['author', $draft->author]; }
        if ($draft->language) {
            // NIP-32 compliant language labeling using ISO-639-1
            $magTags[] = ['L', 'ISO-639-1'];
            $magTags[] = ['l', $draft->language, 'ISO-639-1'];
        }
        foreach ($draft->tags as $t) { $magTags[] = ['t', $t]; }

        // Add category coordinates as 'a' tags
        if ($pubkeyHex) {
            foreach ($draft->categories as $cat) {
                if ($cat->isExistingList()) {
                    // Use the existing coordinate directly
                    $magTags[] = ['a', $cat->existingListCoordinate];
                } elseif ($cat->slug) {
                    // Build coordinate for new category
                    $magTags[] = ['a', sprintf('30040:%s:%s', $pubkeyHex, $cat->slug)];
                }
            }
        }

        // Editing a root index must retain direct kind:30023 references,
        // including its conventional About article and relay hints.
        $existingRoot = null;
        if ($pubkeyHex !== null && $draft->slug !== '') {
            $existingRoot = $events->findByNaddr(30040, $pubkeyHex, $draft->slug);
            $magTags = RootArticleTagPreserver::append($magTags, $existingRoot?->getTags() ?? []);
        }
        // Add zap split to magazine event
        if ($zapSplitHex) {
            $magTags[] = ['zap', $zapSplitHex, '', '100'];
        }

        // Aggregate featured-author 'p' tags across all categories' articles.
        foreach ($magazineAuthorPubkeys as $authorPubkey) {
            $magTags[] = ['p', $authorPubkey];
        }

        $magazineEvent = [
            'kind' => 30040,
            'created_at' => time(),
            'tags' => $magTags,
            'content' => '',
        ];

        // Determine where "Back" should go: skip articles step if all categories are existing lists
        $hasEditableCategories = !empty(array_filter($draft->categories, fn($cat) => !$cat->isExistingList()));
        $backRoute = $hasEditableCategories ? 'mag_wizard_articles' : 'mag_wizard_categories';

        // Skip subdomain step if user already has an active subscription
        $skipSubdomain = $this->hasActiveSubdomainSubscription();

        $redirectUrl = $skipSubdomain
            ? $this->generateUrl('mag_wizard_launched')
            : $this->generateUrl('mag_wizard_subdomain');

        return $this->render('magazine/magazine_review.html.twig', [
            'draft' => $draft,
            'categoryEventsJson' => json_encode($categoryEvents, JSON_UNESCAPED_SLASHES),
            'magazineBaseEventId' => $existingRoot?->getId(),
            'magazineEventJson' => json_encode($magazineEvent, JSON_UNESCAPED_SLASHES),
            'csrfToken' => $this->container->get('security.csrf.token_manager')->getToken('nostr_publish')->getValue(),
            'backRoute' => $backRoute,
            'redirectUrl' => $redirectUrl,
            'skipSubdomain' => $skipSubdomain,
        ]);
    }

    #[Route('/api/index/publish', name: 'api-index-publish', methods: ['POST'])]
    public function publishIndexEvent(
        Request                   $request,
        EntityManagerInterface    $entityManager,
        NostrClient               $nostrClient,
        NostrEventVerifier        $eventVerifier,
        LoggerInterface           $logger,
        UserRolePromoter          $userRolePromoter,
        EventIngestionListener    $eventIngestionListener,
        EventRepository           $events,
    ): JsonResponse {
        $data = json_decode($request->getContent(), true);
        if (!$data || !isset($data['event'])) {
            return new JsonResponse(['error' => 'Invalid request'], 400);
        }

        $signedEvent = $data['event'];

        $eventObj = $eventVerifier->fromArray($signedEvent);

        if (!$eventVerifier->verify($eventObj)) {
            return new JsonResponse(['error' => 'Verification failed'], 400);
        }

        $signature = $eventObj->getSignature();
        if ($signature === null) {
            return new JsonResponse(['error' => 'Missing event signature'], 400);
        }

        // Extract slug from 'd' tag
        $slug = null;
        foreach ($signedEvent['tags'] as $tag) {
            if (isset($tag[0]) && $tag[0] === 'd' && isset($tag[1])) {
                $slug = $tag[1];
                break;
            }
        }
        if (!$slug) {
            return new JsonResponse(['error' => 'Missing d tag/slug'], 400);
        }

        // A review page can remain open while About settings publish a newer root.
        if (array_key_exists('base_event_id', $data)) {
            $baseEventId = $data['base_event_id'];
            if ($baseEventId !== null && (!is_string($baseEventId) || preg_match('/^[a-f0-9]{64}$/D', $baseEventId) !== 1)) {
                return new JsonResponse(['error' => 'Invalid base event ID'], 400);
            }
            $current = $events->findByNaddr(
                $eventObj->getKind()->toInt(),
                $eventObj->getPubkey()->toHex(),
                $slug,
            );
            if ($current?->getId() !== $baseEventId && $current?->getId() !== $eventObj->getId()->toHex()) {
                return new JsonResponse(['error' => 'The magazine changed after this review was opened. Reload the review and sign again.'], 409);
            }
        }
        // Save to persistence as Event entity
        $skipLocalPostPersist = false;
        try {
            $event = new \App\Entity\Event();
            $event->setId($eventObj->getId()->toHex());
            $event->setPubkey($eventObj->getPubkey()->toHex());
            $event->setCreatedAt($eventObj->getCreatedAt()->toInt());
            $event->setKind($eventObj->getKind()->toInt());
            $event->setTags($eventObj->getTags()->toArray());
            $event->setContent((string) $eventObj->getContent());
            $event->setSig($signature->toHex());
            $event->extractAndSetDTag();
            $entityManager->persist($event);
            $entityManager->flush();
        } catch (UniqueConstraintViolationException $e) {
            // Idempotent publish: if it already exists locally, still continue and republish.
            $skipLocalPostPersist = true;
            $logger->info('Index event already exists locally, continuing with relay republish', [
                'event_id' => $eventObj->getId()->toHex(),
                'slug' => $slug,
            ]);
        } catch (\Throwable $e) {
            if (str_contains($e->getMessage(), '23505') || str_contains(strtolower($e->getMessage()), 'duplicate key')) {
                // Some DB drivers wrap duplicates in generic exceptions.
                $skipLocalPostPersist = true;
                $logger->info('Index event already exists locally, continuing with relay republish', [
                    'event_id' => $eventObj->getId()->toHex(),
                    'slug' => $slug,
                ]);
            } else {
                $logger->error('Failed to persist index event to database', [
                    'event_id' => $eventObj->getId()->toHex(),
                    'slug' => $slug,
                    'error' => $e->getMessage(),
                ]);
                return new JsonResponse(['error' => 'Database error: ' . $e->getMessage()], 500);
            }
        }

        // Update graph tables (current_record + parsed_reference) so the
        // magazine appears immediately on the newsstand / bookshelf
        if (!$skipLocalPostPersist) {
            try {
                $eventIngestionListener->processEvent($event);
            } catch (\Throwable $e) {
                $logger->warning('Failed to update graph tables for magazine event', [
                    'event_id' => $eventObj->getId()->toHex(),
                    'slug' => $slug,
                    'error' => $e->getMessage(),
                ]);
                // Non-fatal: graph will be updated by backfill or relay subscription
            }
        }

        // Grant ROLE_EDITOR to the publishing user
        try {
            $userRolePromoter->promoteToEditor($signedEvent['pubkey'] ?? '');
        } catch (\Throwable $e) {
            $logger->warning('Failed to promote user to ROLE_EDITOR', [
                'pubkey' => substr($signedEvent['pubkey'] ?? '', 0, 16) . '...',
                'error' => $e->getMessage(),
            ]);
        }

        // Publish to author's relays (passing empty array lets NostrClient fetch author's relay list)
        $relayResults = [];
        try {
            $logger->info('Publishing magazine event to relays', [
                'event_id' => $eventObj->getId()->toHex(),
                'slug' => $slug,
            ]);

            // Empty array = NostrClient will fetch author's preferred relays
            $relayResults = $nostrClient->publishEvent($eventObj, []);

            $logger->info('Magazine event published to relays', [
                'event_id' => $eventObj->getId()->toHex(),
                'results' => $relayResults,
            ]);
        } catch (\Throwable $e) {
            $logger->warning('Failed to publish magazine event to relays', [
                'event_id' => $eventObj->getId()->toHex(),
                'error' => $e->getMessage(),
            ]);
            // Non-fatal: event is saved locally, relay publishing is best-effort
        }


        return new JsonResponse(['ok' => true]);
    }

    /**
     * Step 5: Choose a subdomain for the magazine (paid).
     * The user can skip this step.
     */
    #[Route('/magazine/wizard/subdomain', name: 'mag_wizard_subdomain')]
    #[IsGranted('ROLE_USER')]
    public function subdomain(Request $request): Response
    {
        $npub = $this->getUser()?->getUserIdentifier();
        $existingSubscription = null;

        if ($npub) {
            $subscription = $this->subdomainService->getByNpub($npub);
            if ($subscription !== null &&
                ($subscription->getStatus()->value === 'active' ||
                 $subscription->getStatus()->value === 'pending')) {
                $existingSubscription = $subscription;
            }

            // If user already has an active subscription, skip straight to done
            if ($existingSubscription !== null && $existingSubscription->getStatus()->value === 'active') {
                return $this->redirectToRoute('mag_wizard_launched');
            }
        }

        // Build the magazine coordinate from the wizard draft
        $magazineCoordinate = '';
        $draft = $this->getDraft($request);
        if ($draft && $draft->slug && $npub) {
            try {
                $key = new NostrKeyService();
                $pubkeyHex = $key->convertToHex($npub);
                if ($pubkeyHex) {
                    $magazineCoordinate = sprintf('30040:%s:%s', $pubkeyHex, $draft->slug);
                }
            } catch (\Throwable $e) {
                // Non-fatal — user can enter manually
            }
        }

        return $this->render('magazine/magazine_subdomain.html.twig', [
            'currentStep' => 5,
            'baseDomain' => $this->subdomainService->getBaseDomain(),
            'existingSubscription' => $existingSubscription,
            'magazineCoordinate' => $magazineCoordinate,
            'priceInSats' => \App\Entity\PublicationSubdomainSubscription::PRICE_SATS,
        ]);
    }

    /**
     * Step 6: Done — confirmation, tips & next steps.
     */
    #[Route('/magazine/wizard/launched', name: 'mag_wizard_launched')]
    #[IsGranted('ROLE_USER')]
    public function launched(
        Request                $request,
        EventIngestionListener $eventIngestionListener,
        EntityManagerInterface $entityManager,
    ): Response {
        $npub = $this->getUser()?->getUserIdentifier();
        $existingSubscription = null;

        if ($npub) {
            $subscription = $this->subdomainService->getByNpub($npub);
            if ($subscription !== null &&
                ($subscription->getStatus()->value === 'active' ||
                 $subscription->getStatus()->value === 'pending')) {
                $existingSubscription = $subscription;
            }
        }

        // Clear the blog journey flag if present
        $request->getSession()->remove('blog_journey');

        // Read the just-published magazine slug from the session draft so the
        // "View magazine" button can link directly to the new magazine.
        $magazineSlug = null;
        $draft = $this->getDraft($request);
        if ($draft?->slug) {
            $magazineSlug = $draft->slug;
        }

        // Proactively repair the graph for the just-published magazine.
        // The api-index-publish endpoint calls processEvent() inside a non-fatal
        // try/catch — if it silently failed, current_record is stale and the
        // magazine won't appear in the listing. Re-running processRawEvent() here
        // (idempotent) ensures current_record is up to date before ZineList renders.
        if ($magazineSlug && $npub) {
            $this->refreshMagazineGraph(
                $magazineSlug,
                $draft,
                $npub,
                $eventIngestionListener,
                $entityManager,
            );
        }

        $skipSubdomain = $this->hasActiveSubdomainSubscription();

        return $this->render('magazine/magazine_launched.html.twig', [
            'currentStep' => $skipSubdomain ? 5 : 6,
            'existingSubscription' => $existingSubscription,
            'baseDomain' => $this->subdomainService->getBaseDomain(),
            'skipSubdomain' => $skipSubdomain,
            'magazineSlug' => $magazineSlug,
        ]);
    }

    /**
     * API: Check subdomain availability (used by subdomain step).
     */
    #[Route('/magazine/wizard/api/subdomain-check', name: 'mag_wizard_subdomain_check', methods: ['GET'])]
    public function subdomainCheck(Request $request): JsonResponse
    {
        $name = trim((string) $request->query->get('name', ''));

        if ($name === '' || strlen($name) < 3) {
            return $this->json(['available' => false, 'reason' => 'Subdomain must be at least 3 characters.']);
        }

        if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', $name)) {
            return $this->json(['available' => false, 'reason' => 'Only lowercase letters, numbers, and hyphens allowed.']);
        }

        try {
            $available = $this->subdomainService->isSubdomainAvailable($name);
            return $this->json([
                'available' => $available,
                'reason' => $available ? null : 'This subdomain is already taken.',
                'preview' => $name . '.' . $this->subdomainService->getBaseDomain(),
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('Subdomain check failed', ['error' => $e->getMessage()]);
            return $this->json(['available' => false, 'reason' => 'Unable to check availability right now.']);
        }
    }

    /**
     * Start a new magazine — clears any existing session draft and begins fresh.
     * All "Create magazine" entry-point links should use this route so users never
     * accidentally continue editing a previously-created magazine.
     */
    #[Route('/magazine/wizard/new', name: 'mag_wizard_new')]
    public function newMagazine(Request $request): Response
    {
        $this->clearDraft($request);
        return $this->redirectToRoute('mag_wizard_setup');
    }

    #[Route('/magazine/wizard/cancel', name: 'mag_wizard_cancel', methods: ['GET'])]
    public function cancel(Request $request): Response
    {
        $this->clearDraft($request);
        $this->addFlash('info', 'Magazine setup canceled.');
        return $this->redirectToRoute('home');
    }

    #[Route('/magazine/wizard/edit/{slug}', name: 'mag_wizard_edit')]
    public function editStart(string $slug, EntityManagerInterface $entityManager, Request $request): Response
    {
        // Load magazine event from database
        $sql = "SELECT e.* FROM event e
                WHERE e.tags @> ?::jsonb
                LIMIT 1";

        $conn = $entityManager->getConnection();
        $result = $conn->executeQuery($sql, [
            json_encode([['d', $slug]])
        ]);

        $magEventData = $result->fetchAssociative();

        if ($magEventData === false) {
            throw $this->createNotFoundException('Magazine not found');
        }

        $tags = json_decode($magEventData['tags'], true);

        $draft = new MagazineDraft();
        $draft->slug = $slug;
        $draft->title = $this->getTagValue($tags, 'title') ?? '';
        $draft->summary = $this->getTagValue($tags, 'summary') ?? '';
        $draft->imageUrl = $this->getTagValue($tags, 'image') ?? '';
        $draft->language = $this->getTagValue($tags, 'l');
        $draft->tags = $this->getAllTagValues($tags, 't');
        $draft->author = $this->getTagValue($tags, 'author');
        $draft->categories = [];

        // Load zap split npub from existing magazine event (admin feature)
        foreach ($tags as $t) {
            if (is_array($t) && ($t[0] ?? null) === 'zap' && isset($t[1])) {
                try {
                    $draft->zapSplitNpub = (static function (string $pubkey): string { return PublicKey::fromHex(strtolower(trim($pubkey)))?->toBech32() ?? throw new \InvalidArgumentException('Not a valid hex pubkey'); })((string) ((string)$t[1]));
                } catch (\Throwable $e) {
                    // If hex-to-npub conversion fails, skip
                }
                break; // Only take the first zap tag
            }
        }

        $userListCoordinates = array_map(
            static fn (array $list): string => sprintf('30040:%s:%s', $list['pubkey'], $list['slug']),
            $this->readingListManager->getUserReadingLists(),
        );

        // For each category coordinate (30040:pubkey:slug), load its index and map
        foreach ($tags as $t) {
            if (is_array($t) && ($t[0] ?? null) === 'a' && isset($t[1]) && str_starts_with((string)$t[1], '30040:')) {
                $coordinate = (string)$t[1];
                $parts = explode(':', $coordinate, 3);
                if (count($parts) !== 3) { continue; }
                [$kind, $catPubkey, $catSlug] = $parts;

                // Query database for category event
                $catResult = $conn->executeQuery(
                    "SELECT e.* FROM event e WHERE e.kind = 30040 AND e.pubkey = ? AND e.tags @> ?::jsonb LIMIT 1",
                    [$catPubkey, json_encode([['d', $catSlug]])],
                );
                $catEventData = $catResult->fetchAssociative();

                if ($catEventData === false) { continue; }

                $ctags = json_decode($catEventData['tags'], true);
                $cat = new CategoryDraft();
                $cat->slug = $catSlug;
                $cat->title = $this->getTagValue($ctags, 'title') ?? '';
                $cat->summary = $this->getTagValue($ctags, 'summary') ?? '';
                $cat->image = $this->getTagValue($ctags, 'image') ?? '';
                $cat->tags = $this->getAllTagValues($ctags, 't');

                // Existing lists owned by this user are dropdown choices even when
                // they share the magazine author's pubkey.
                if (in_array($coordinate, $userListCoordinates, true)) {
                    $cat->existingListCoordinate = $coordinate;
                }

                $cat->articles = [];
                foreach ($ctags as $ct) {
                    if (is_array($ct) && ($ct[0] ?? null) === 'a' && isset($ct[1])) {
                        $cat->articles[] = (string)$ct[1];
                    }
                }
                $draft->categories[] = $cat;
            }
        }

        $this->saveDraft($request, $draft);
        return $this->redirectToRoute('mag_wizard_setup');
    }

    /**
     * Re-run graph ingestion for the just-published magazine and its categories.
     *
     * api-index-publish calls processEvent() inside a non-fatal try/catch.
     * If that call silently failed (e.g. a constraint on parsed_reference), the
     * current_record table is stale and the magazine won't appear in ZineList.
     * processRawEvent() is idempotent: safe to call again here.
     */
    private function refreshMagazineGraph(
        string                 $magazineSlug,
        ?MagazineDraft         $draft,
        string                 $npub,
        EventIngestionListener $eventIngestionListener,
        EntityManagerInterface $entityManager,
    ): void {
        try {
            $key = new NostrKeyService();
            $pubkeyHex = $key->convertToHex($npub);
        } catch (\Throwable) {
            return;
        }

        // Collect all d-tags to re-process: the magazine index + every new category
        $dTags = [$magazineSlug];
        if ($draft) {
            foreach ($draft->categories as $cat) {
                if (!$cat->isExistingList() && $cat->slug) {
                    $dTags[] = $cat->slug;
                }
            }
        }

        $conn = $entityManager->getConnection();

        foreach ($dTags as $dTag) {
            try {
                $row = $conn->fetchAssociative(
                    "SELECT id, pubkey, kind, created_at, tags, content, sig
                     FROM event
                     WHERE kind = 30040
                       AND pubkey = :pubkey
                       AND tags @> :dtag::jsonb
                     ORDER BY created_at DESC
                     LIMIT 1",
                    [
                        'pubkey' => $pubkeyHex,
                        'dtag'   => json_encode([['d', $dTag]]),
                    ]
                );

                if ($row === false) {
                    continue;
                }

                $raw = new \stdClass();
                $raw->id         = $row['id'];
                $raw->pubkey     = $row['pubkey'];
                $raw->kind       = (int) $row['kind'];
                $raw->created_at = (int) $row['created_at'];
                $raw->tags       = json_decode((string) $row['tags'], true) ?? [];
                $raw->content    = $row['content'] ?? '';
                $raw->sig        = $row['sig'] ?? '';

                $eventIngestionListener->processRawEvent($raw);

                $this->logger->debug('MagazineWizardController: graph refreshed', [
                    'slug' => $dTag,
                    'event_id' => substr($raw->id, 0, 16) . '...',
                ]);
            } catch (\Throwable $e) {
                // Non-fatal; the list will show the previous state if this fails
                $this->logger->warning('MagazineWizardController: graph refresh failed for slug', [
                    'slug'  => $dTag,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function getTagValue(array $tags, string $name): ?string
    {
        foreach ($tags as $t) {
            if (is_array($t) && ($t[0] ?? null) === $name && isset($t[1])) {
                return (string)$t[1];
            }
        }
        return null;
    }

    private function getAllTagValues(array $tags, string $name): array
    {
        $out = [];
        foreach ($tags as $t) {
            if (is_array($t) && ($t[0] ?? null) === $name && isset($t[1])) {
                $out[] = (string)$t[1];
            }
        }
        return $out;
    }

    private function getDraft(Request $request): ?MagazineDraft
    {
        $data = $request->getSession()->get(self::SESSION_KEY);
        return $data instanceof MagazineDraft ? $data : null;
    }

    private function saveDraft(Request $request, MagazineDraft $draft): void
    {
        $request->getSession()->set(self::SESSION_KEY, $draft);
    }

    private function clearDraft(Request $request): void
    {
        $request->getSession()->remove(self::SESSION_KEY);
    }

    /**
     * Check if the current user already has an active subdomain subscription,
     * meaning step 5 (subdomain) can be skipped in the wizard.
     */
    private function hasActiveSubdomainSubscription(): bool
    {
        $npub = $this->getUser()?->getUserIdentifier();
        if (!$npub) {
            return false;
        }

        $subscription = $this->subdomainService->getByNpub($npub);
        return $subscription !== null && $subscription->getStatus()->value === 'active';
    }

    private function slugifyWithRandom(string $title): string
    {
        $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $title)) ?? '');
        $slug = trim(preg_replace('/-+/', '-', $slug) ?? '', '-');
        $rand = substr(bin2hex(random_bytes(4)), 0, 6);
        return $slug !== '' ? ($slug . '-' . $rand) : $rand;
    }

    /**
     * Extract unique author pubkeys from article coordinates ("kind:pubkey:slug"),
     * limited to longform (30023) and draft (30024) references.
     *
     * @param array<int, mixed> $coordinates
     * @return array<int, string>
     */
    private function extractArticleAuthorPubkeys(array $coordinates): array
    {
        $authors = [];
        foreach ($coordinates as $coordinate) {
            if (!is_string($coordinate) || $coordinate === '') {
                continue;
            }
            $parts = explode(':', $coordinate, 3);
            if (count($parts) !== 3) {
                continue;
            }
            [$kind, $authorPubkey] = $parts;
            if (!in_array($kind, ['30023', '30024'], true) || $authorPubkey === '') {
                continue;
            }
            if (!in_array($authorPubkey, $authors, true)) {
                $authors[] = $authorPubkey;
            }
        }

        return $authors;
    }

    /**
     * Convert naddr to coordinate format (kind:pubkey:identifier)
     * If already a coordinate, returns as-is
     *
     * @param string $input Either naddr or coordinate
     * @return string|null Coordinate string or null if invalid
     */
    private function parseNaddr(string $input): ?string
    {
        $input = trim($input);

        if (empty($input)) {
            return null;
        }

        // If already a coordinate format (kind:pubkey:slug), return as-is
        if (preg_match('/^\d+:[a-f0-9]{64}:.+$/i', $input)) {
            return $input;
        }

        // Try to decode as naddr
        if (str_starts_with($input, 'naddr1')) {
            try {
                $helper = new NostrNip19Service();
                $decoded = $helper->decode($input);

                // The library returns 'author' (not 'pubkey') for naddr
                if (!isset($decoded['kind'], $decoded['author'], $decoded['identifier'])) {
                    return null;
                }

                return sprintf('%d:%s:%s', $decoded['kind'], $decoded['author'], $decoded['identifier']);
            } catch (\Throwable $e) {
                return null;
            }
        }

        return null;
    }

    /**
     * Load metadata from an existing list event by coordinate
     */
    private function loadExistingListMetadata(CategoryDraft $cat, EntityManagerInterface $entityManager): void
    {
        if (!$cat->existingListCoordinate) {
            return;
        }

        // Parse coordinate: 30040:pubkey:slug
        $parts = explode(':', $cat->existingListCoordinate, 3);
        if (count($parts) !== 3) {
            return; // Invalid coordinate format
        }

        [, $pubkey, $slug] = $parts;
        $cat->slug = $slug;

        // Query database for the list event
        $sql = "SELECT e.* FROM event e
                WHERE e.tags @> ?::jsonb
                AND e.pubkey = ?
                AND e.kind = 30040
                ORDER BY e.created_at DESC
                LIMIT 1";

        try {
            $conn = $entityManager->getConnection();
            $result = $conn->executeQuery($sql, [
                json_encode([['d', $slug]]),
                $pubkey
            ]);

            $eventData = $result->fetchAssociative();

            if ($eventData !== false) {
                $tags = json_decode($eventData['tags'], true);

                // Load metadata from existing event
                $cat->title = $this->getTagValue($tags, 'title') ?? $cat->title;
                $cat->summary = $this->getTagValue($tags, 'summary') ?? '';
                $cat->image = $this->getTagValue($tags, 'image') ?? '';
                $cat->tags = $this->getAllTagValues($tags, 't');

                // Load article coordinates
                $cat->articles = [];
                foreach ($tags as $t) {
                    if (is_array($t) && ($t[0] ?? null) === 'a' && isset($t[1])) {
                        $cat->articles[] = (string)$t[1];
                    }
                }
            }
        } catch (\Throwable $e) {
            // If we can't load the list, just keep the coordinate
            // The user can still proceed and the coordinate will be used as-is
        }
    }
}
