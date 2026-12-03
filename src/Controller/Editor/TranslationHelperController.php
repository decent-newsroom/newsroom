<?php

declare(strict_types=1);

namespace App\Controller\Editor;

use App\Entity\Article;
use App\Enum\KindsEnum;
use App\Service\Cache\RedisCacheService;
use App\Service\Nostr\NostrKeyService;
use App\Service\Nostr\NostrNip19Service;
use App\Service\Reader\ArticleAccessService;
use App\Service\Reader\ContentAuthorAccessPolicy;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

class TranslationHelperController extends AbstractController
{
    public function __construct(
        private readonly RedisCacheService $redisCacheService,
        private readonly ContentAuthorAccessPolicy $authorAccess,
        private readonly ArticleAccessService $articleAccess,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Translation helper page — hidden route (not listed in navigation).
     */
    #[Route('/translation-helper', name: 'translation_helper')]
    #[IsGranted('ROLE_USER')]
    public function index(): Response
    {
        return $this->render('editor/translation_helper.html.twig');
    }

    /**
     * API: read the locally stored raw Nostr event for an article.
     * Returns the full raw event JSON so the frontend can clone and modify tags.
     */
    #[Route('/api/translation/fetch-article', name: 'api_translation_fetch_article', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function fetchArticle(
        Request $request,
        EntityManagerInterface $em,
    ): JsonResponse {
        $data = json_decode($request->getContent(), true);
        $input = is_array($data) && is_string($data['input'] ?? null) ? trim($data['input']) : '';

        if (empty($input)) {
            return $this->json(['error' => 'No naddr or coordinate provided.'], 400);
        }

        // Parse naddr if provided
        $coordinate = $input;
        if (str_starts_with($input, 'naddr1') || str_starts_with($input, 'nostr:naddr1')) {
            $naddr = preg_replace('/^nostr:/', '', $input);
            $coordinate = $this->parseNaddr($naddr);
            if (!$coordinate) {
                return $this->json(['error' => 'Invalid naddr format.'], 400);
            }
        }

        // Parse coordinate
        $parsed = $this->parseCoordinate($coordinate);
        if (!$parsed) {
            return $this->json(['error' => 'Invalid coordinate format. Expected kind:pubkey:slug'], 400);
        }

        if (!in_array($parsed['kind'], [KindsEnum::LONGFORM->value, KindsEnum::LONGFORM_DRAFT->value], true)) {
            return $this->json(['error' => $this->translator->trans('translation_helper.unsupported_kind')], 400);
        }

        if ($parsed['kind'] === KindsEnum::LONGFORM_DRAFT->value) {
            try {
                $viewer = $this->getUser();
                if (!$viewer || (new NostrKeyService())->convertToHex($viewer->getUserIdentifier()) !== $parsed['pubkey']) {
                    return $this->localUnavailable();
                }
            } catch (\Throwable) {
                return $this->localUnavailable();
            }
        }

        $this->authorAccess->assertReadable($parsed['pubkey']);
        $coordinate = sprintf('%d:%s:%s', $parsed['kind'], $parsed['pubkey'], $parsed['slug']);
        $article = $em->getRepository(Article::class)->findOneBy([
            'pubkey' => $parsed['pubkey'],
            'slug'   => $parsed['slug'],
            'kind'   => KindsEnum::from($parsed['kind']),
        ], ['createdAt' => 'DESC', 'eventId' => 'ASC']);

        if ($article && $article->getRaw()) {
            if ($article->isEssayistExclusive() && !$this->articleAccess->canViewEssayistExclusive($this->getUser(), $article)) {
                return $this->localUnavailable();
            }
            $raw = $article->getRaw();

            $response = $this->json([
                'success'    => true,
                'source'     => 'database',
                'coordinate' => $coordinate,
                'event'      => $raw,
                'author'     => $this->resolveAuthorName($parsed['pubkey']),
            ]);
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        }

        return $this->localUnavailable();
    }

    private function localUnavailable(): JsonResponse
    {
        return $this->json(['error' => $this->translator->trans('translation_helper.local_unavailable')], 404);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    private function parseNaddr(string $naddr): ?string
    {
        try {
            if (!str_starts_with($naddr, 'naddr1')) {
                return null;
            }

            $helper = new NostrNip19Service();
            $decoded = $helper->decode($naddr);

            if (!isset($decoded['kind'], $decoded['pubkey'], $decoded['identifier'])) {
                return null;
            }

            return sprintf('%d:%s:%s', $decoded['kind'], $decoded['pubkey'], $decoded['identifier']);
        } catch (\Throwable) {
            return null;
        }
    }

    private function parseCoordinate(string $coordinate): ?array
    {
        $parts = explode(':', $coordinate, 3);
        if (count($parts) !== 3) {
            return null;
        }

        if (!ctype_digit($parts[0])) {
            return null;
        }

        if (!preg_match('/^[a-f0-9]{64}$/i', $parts[1])) {
            return null;
        }

        return [
            'kind'   => (int) $parts[0],
            'pubkey' => strtolower($parts[1]),
            'slug'   => $parts[2],
        ];
    }

    private function resolveAuthorName(string $pubkey): string
    {
        try {
            $metadata = $this->redisCacheService->getMetadata($pubkey, false);
            $name = $metadata->displayName ?: $metadata->name;
            if ($name) {
                return $name;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Translation helper could not read local author metadata.', [
                'pubkey' => $pubkey,
                'exception' => $e,
            ]);
        }

        try {
            $key = new NostrKeyService();
            $npub = $key->convertPublicKeyToBech32($pubkey);
            return substr($npub, 0, 12) . '…' . substr($npub, -4);
        } catch (\Throwable) {
            return 'Unknown';
        }
    }
}
