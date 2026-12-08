<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\UserMetadata;
use App\Entity\User;
use App\Enum\FollowPackPurpose;
use App\Enum\KindsEnum;
use App\Enum\RolesEnum;
use App\Repository\EventRepository;
use App\Repository\FollowPackSourceRepository;
use App\Repository\UserEntityRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Essayist\EssayistMemberActivityService;
use App\Service\FollowPackService;
use App\Service\UserMuteListService;
use App\Service\Reader\ContentAuthorAccessPolicy;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/essayist')]
class EssayistController extends AbstractController
{
    #[Route('', name: 'app_static_essayist', methods: ['GET'])]
    public function index(Request $request, UserEntityRepository $userRepository): Response
    {
        $user  = $this->getUser();
        $roles = $user instanceof User ? $user->getRoles() : [];

        return $this->render('static/essayist.html.twig', [
            'isMember'          => in_array(RolesEnum::ESSAYIST_MEMBER->value, $roles, true),
            'isPending'         => in_array(RolesEnum::ESSAYIST_CANDIDATE->value, $roles, true),
            'isAdmin'           => in_array('ROLE_ADMIN', $roles, true),
            'memberCount'       => $userRepository->countByRole(RolesEnum::ESSAYIST_MEMBER->value),
            'joinStatus'        => $request->query->get('join_status'),
        ]);
    }

    #[Route('/request-access', name: 'app_static_essayist_request_access', methods: ['POST'])]
    public function requestAccess(Request $request, EntityManagerInterface $em): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->redirectToRoute('app_static_essayist', ['join_status' => 'login_required']);
        }

        $token = (string) $request->request->get('_token', '');
        if (!$this->isCsrfTokenValid('essayist_request_access', $token)) {
            return $this->redirectToRoute('app_static_essayist', ['join_status' => 'invalid_csrf']);
        }

        $roles = $user->getRoles();

        if (in_array(RolesEnum::ESSAYIST_MEMBER->value, $roles, true)) {
            return $this->redirectToRoute('app_static_essayist', ['join_status' => 'already_member']);
        }

        if (in_array(RolesEnum::ESSAYIST_CANDIDATE->value, $roles, true)) {
            return $this->redirectToRoute('app_static_essayist', ['join_status' => 'already_pending']);
        }

        $user->addRole(RolesEnum::ESSAYIST_CANDIDATE->value);
        $em->persist($user);
        $em->flush();

        return $this->redirectToRoute('app_static_essayist', ['join_status' => 'request_created']);
    }

    /**
     * Members directory with optional zaps for members with a Lightning address.
     *
     * Access: logged in AND (member | candidate | admin). Anons redirect to
     * the landing page with `join_status=login_required`; logged-in users
     * without one of the gating roles redirect with `join_status=access_denied`.
     */
    #[Route('/members', name: 'app_essayist_members', methods: ['GET'])]
    public function members(
        UserEntityRepository $userRepository,
        RedisCacheService $redisCacheService,
        EventRepository $eventRepository,
        LoggerInterface $logger,
    ): Response {
        /** @var User|null $viewer */
        $viewer = $this->getUser();
        if (!$viewer instanceof User) {
            return $this->redirectToRoute('app_static_essayist', ['join_status' => 'login_required']);
        }

        $viewerRoles = $viewer->getRoles();
        $allowed = in_array(RolesEnum::ESSAYIST_MEMBER->value, $viewerRoles, true)
            || in_array(RolesEnum::ESSAYIST_CANDIDATE->value, $viewerRoles, true)
            || in_array('ROLE_ADMIN', $viewerRoles, true);

        if (!$allowed) {
            return $this->redirectToRoute('app_static_essayist', ['join_status' => 'access_denied']);
        }

        $members = $userRepository->findByRoleWithQuery(RolesEnum::ESSAYIST_MEMBER->value, null, 500);

        // Resolve metadata + lud16 from Redis (falls back to the User's stored lud16).
        $hexPubkeys = [];
        $npubToHex  = [];
        foreach ($members as $member) {
            $npub = $member->getNpub();
            $normalized = strtolower(trim((string) $npub));
            try {
                $hex = str_starts_with($normalized, 'npub1')
                    ? PublicKey::fromBech32($normalized)?->toHex()
                    : null;
                if ($hex === null) {
                    throw new \InvalidArgumentException('Missing or invalid npub');
                }
                $hexPubkeys[] = $hex;
                $npubToHex[$npub] = $hex;
            } catch (\Throwable $e) {
                $logger->debug('Essayist members: skipping member with invalid npub', ['user_id' => $member->getId()]);
            }
        }
        $metadataMap = !empty($hexPubkeys) ? $redisCacheService->getMultipleMetadata($hexPubkeys, false) : [];

        // ── Resolve viewer's follow set (kind:3) for "follows first" sorting ──
        $followSet = [];
        try {
            $viewerHex = (static function (string $npub): string { $npub = strtolower(trim($npub)); if (str_starts_with($npub, 'nostr:')) { $npub = substr($npub, 6); } return PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub'); })((string) ($viewer->getUserIdentifier()));
            $followsEvent = $eventRepository->findLatestByPubkeyAndKind($viewerHex, KindsEnum::FOLLOWS->value);
            if ($followsEvent !== null) {
                foreach ($followsEvent->getTags() as $tag) {
                    if (is_array($tag) && ($tag[0] ?? '') === 'p' && isset($tag[1]) && PublicKey::fromHex(strtolower(trim((string) ($tag[1])))) !== null) {
                        $followSet[$tag[1]] = true;
                    }
                }
            }
        } catch (\Throwable $e) {
            $logger->debug('Essayist members: could not resolve viewer follows', ['error' => $e->getMessage()]);
        }

        $rows = [];
        foreach ($members as $member) {
            $npub = (string) $member->getNpub();
            $hex  = $npubToHex[$npub] ?? null;
            if ($hex === null) {
                continue;
            }
            $npub = PublicKey::fromHex($hex)->toBech32();
            $meta = $metadataMap[$hex] ?? null;
            $std  = $meta ? (method_exists($meta, 'toStdClass') ? $meta->toStdClass() : $meta) : null;

            $lud16 = $member->getLud16() ?: ($std?->lud16 ?? null);
            if (is_array($lud16)) {
                $lud16 = $lud16[0] ?? null;
            }
            $memberRoles = $member->getRoles();
            $isFollowed  = $hex !== null && isset($followSet[$hex]);
            $isEarlyBird = in_array(RolesEnum::ESSAYIST_EARLY_BIRD->value, $memberRoles, true);

            // Three-bucket sort key: 0 = follow, 1 = early bird, 2 = other.
            $sortBucket = $isFollowed ? 0 : ($isEarlyBird ? 1 : 2);

            $rows[] = [
                'pubkey'      => $hex,
                'npub'        => $npub,
                'displayName' => $std?->display_name ?? $std?->name ?? $member->getDisplayName() ?? $member->getName() ?? $npub,
                'picture'     => $std?->picture ?? $member->getPicture() ?? '',
                'about'       => $std?->about ?? $member->getAbout() ?? '',
                'nip05'       => is_array($std?->nip05 ?? '') ? ($std->nip05[0] ?? '') : ($std?->nip05 ?? $member->getNip05() ?? ''),
                'lud16'       => $lud16,
                'isFollowed'  => $isFollowed,
                'isEarlyBird' => $isEarlyBird,
                '_sortBucket' => $sortBucket,
                '_rand'       => mt_rand(),
            ];
        }

        // Sort: follows first, then early birds, then others. Randomise within each bucket.
        usort($rows, static function (array $a, array $b): int {
            return ($a['_sortBucket'] <=> $b['_sortBucket'])
                ?: ($a['_rand'] <=> $b['_rand']);
        });

        $isMember  = in_array(RolesEnum::ESSAYIST_MEMBER->value, $viewerRoles, true);
        $isAdmin   = in_array('ROLE_ADMIN', $viewerRoles, true);

        return $this->render('essayist/members.html.twig', [
            'members'         => $rows,
            'isLoggedIn'      => true,
            'isMember'        => $isMember,
            'isAdmin'         => $isAdmin,
            'followCount'     => count($followSet),
        ]);
    }

    /**
     * Members-only article feed from the Essayist relay.
     * Admins can access as a preview regardless of membership status.
     */
    #[Route('/feed', name: 'app_essayist_feed', methods: ['GET'])]
    public function feed(\App\Service\Essayist\EssayistFeedService $feedService, LoggerInterface $logger): Response {
        /** @var User|null $user */
        $user = $this->getUser();

        if (!$user instanceof User) {
            return $this->redirectToRoute('app_static_essayist', ['join_status' => 'login_required']);
        }

        $roles   = $user->getRoles();
        $isAdmin = in_array('ROLE_ADMIN', $roles, true);

        if (!$isAdmin && !in_array(RolesEnum::ESSAYIST_MEMBER->value, $roles, true)) {
            return $this->redirectToRoute('app_static_essayist', ['join_status' => 'access_denied']);
        }

        try {
            $data = $feedService->latest($user, 50);
            $data['feedUnavailable'] = false;
        } catch (\Throwable $e) {
            $logger->warning('Essayist feed unavailable', ['error' => $e->getMessage()]);
            $data = ['articles' => [], 'authorsMetadata' => [], 'feedUnavailable' => true];
        }

        return $this->render('essayist/feed.html.twig', $data + ['isAdmin' => $isAdmin]);
    }

    /**
     * Personalized home page for Essayist members.
     * Shows tabs: For You / Follows / Topics, plus a featured writers sidebar.
     */
    #[Route('/home', name: 'app_essayist_home', methods: ['GET'])]
    public function home(
        FollowPackSourceRepository $followPackSourceRepository,
        FollowPackService $followPackService,
        RedisCacheService $redisCacheService,
    ): Response {
        /** @var User|null $user */
        $user = $this->getUser();

        if (!$user instanceof User) {
            return $this->redirectToRoute('app_static_essayist', ['join_status' => 'login_required']);
        }

        $roles   = $user->getRoles();
        $isAdmin = in_array('ROLE_ADMIN', $roles, true);

        if (!$isAdmin && !in_array(RolesEnum::ESSAYIST_MEMBER->value, $roles, true)) {
            return $this->redirectToRoute('app_static_essayist', ['join_status' => 'access_denied']);
        }

        // ── Featured ESSAYIST_WRITERS follow pack ──
        $featuredPackInfo    = null;
        $featuredPackMembers = [];

        try {
            $packSource = $followPackSourceRepository->findByPurpose(FollowPackPurpose::ESSAYIST_WRITERS);
            if ($packSource) {
                $pubkeys = $followPackService->getPubkeysFromCoordinate($packSource->getCoordinate());
                if (!empty($pubkeys)) {
                    $metaMap = $redisCacheService->getMultipleMetadata($pubkeys, false);
                    foreach ($pubkeys as $hex) {
                        $meta = $metaMap[$hex] ?? null;
                        $std  = $meta ? ($meta instanceof UserMetadata ? $meta->toStdClass() : $meta) : null;
                        $featuredPackMembers[] = [
                            'pubkey'      => $hex,
                            'npub'        => (static function (string $pubkey): string { return PublicKey::fromHex(strtolower(trim($pubkey)))?->toBech32() ?? throw new \InvalidArgumentException('Not a valid hex pubkey'); })((string) ($hex)),
                            'displayName' => $std?->display_name ?? $std?->name ?? '',
                            'picture'     => $std?->picture ?? '',
                            'nip05'       => (is_array($std?->nip05 ?? '') ? ($std->nip05[0] ?? '') : ($std?->nip05 ?? '')),
                        ];
                    }
                    // Extract pack coordinate parts for link generation
                    $parts = explode(':', $packSource->getCoordinate(), 3);
                    if (count($parts) === 3) {
                        $featuredPackInfo = [
                            'coordinate' => $packSource->getCoordinate(),
                            'npub'       => (static function (string $pubkey): string { return PublicKey::fromHex(strtolower(trim($pubkey)))?->toBech32() ?? throw new \InvalidArgumentException('Not a valid hex pubkey'); })((string) ($parts[1])),
                            'dtag'       => $parts[2],
                        ];
                    }
                }
            }
        } catch (\Throwable) {
            // Non-critical — proceed without featured pack
        }

        return $this->render('essayist/home.html.twig', [
            'isAdmin'             => $isAdmin,
            'featuredPackInfo'    => $featuredPackInfo,
            'featuredPackMembers' => $featuredPackMembers,
        ]);
    }

    /**
     * Turbo Frame tab endpoint for the Essayist personalized home page.
     */
    #[Route('/home/tab/{tab}', name: 'app_essayist_home_tab', requirements: ['tab' => 'foryou|follows|topics|activity'])]
    public function homeFeedTab(
        string $tab,
        EssayistMemberActivityService $memberActivityService,
        UserMuteListService $userMuteListService,
        ContentAuthorAccessPolicy $authorAccess,
        LoggerInterface $logger,
        \App\Service\Essayist\EssayistFeedService $feedService,
    ): Response {
        /** @var User|null $user */
        $user = $this->getUser();

        if (!$user instanceof User) {
            return $this->render('essayist/tabs/_foryou.html.twig', [
                'articles'        => [],
                'authorsMetadata' => [],
                'isLoggedIn'      => false,
            ]);
        }

        $roles   = $user->getRoles();
        $isAdmin = in_array('ROLE_ADMIN', $roles, true);

        if (!$isAdmin && !in_array(RolesEnum::ESSAYIST_MEMBER->value, $roles, true)) {
            return $this->render('essayist/tabs/_foryou.html.twig', [
                'articles'        => [],
                'authorsMetadata' => [],
                'isLoggedIn'      => true,
                'accessDenied'    => true,
            ]);
        }

        if ($tab !== 'activity') {
            try {
                $data = $feedService->tab($user, $tab);
                return $this->render('essayist/tabs/_' . $tab . '.html.twig', $data + ['isLoggedIn' => true]);
            } catch (\Throwable $e) {
                $logger->warning('Essayist tab unavailable', ['tab' => $tab, 'error' => $e->getMessage()]);
                return $this->render('essayist/tabs/_unavailable.html.twig');
            }
        }

        try {
            $pubkeyHex = (static function (string $npub): string { $npub = strtolower(trim($npub)); if (str_starts_with($npub, 'nostr:')) { $npub = substr($npub, 6); } return PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub'); })((string) ($user->getUserIdentifier()));
            $mutedPubkeys = $userMuteListService->getMutedPubkeysStrict($pubkeyHex);
            $activity = $memberActivityService->getRecentActivity(60);
            $pubkeys = array_map(static fn (array $item): string => (string) $item['event']->getPubkey(), $activity);
            $excluded = array_merge($mutedPubkeys, $authorAccess->suppressedPubkeys($pubkeys));
            $activity = array_values(array_filter(
                $activity,
                static fn (array $item): bool => !in_array(strtolower((string) $item['event']->getPubkey()), $excluded, true),
            ));

            return $this->render('essayist/tabs/_activity.html.twig', [
                'isLoggedIn' => true,
                'activity' => $activity,
            ]);
        } catch (\Throwable $e) {
            $logger->error('EssayistHome: local activity unavailable', ['error' => $e->getMessage()]);
            return $this->render('essayist/tabs/_unavailable.html.twig');
        }
    }

}
