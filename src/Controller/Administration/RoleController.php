<?php

declare(strict_types=1);

namespace App\Controller\Administration;

use App\Entity\User;
use App\Enum\RolesEnum;
use App\Form\RoleType;
use App\Repository\UserEntityRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\MutedPubkeysService;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

class RoleController extends AbstractController
{
    #[Route('/admin/roles/users', name: 'admin_roles_users')]
    public function usersWithRoles(Request $request, UserEntityRepository $userRepository, RedisCacheService $redisCacheService): Response
    {
        $page = max(1, (int)$request->query->get('page', 1));
        $perPage = 20;
        $offset = ($page - 1) * $perPage;

        $total = $userRepository->countUsersWithAnyRoles();
        $users = $userRepository->findUsersWithAnyRolesPaginated($perPage, $offset);
        $usersWithRolesData = $this->enrichUsersWithMetadata($users, $redisCacheService);

        // Pagerfanta for pagination controls
        $pager = new \Pagerfanta\Pagerfanta(new \Pagerfanta\Adapter\FixedAdapter($total, $users));
        $pager->setMaxPerPage($perPage);
        $pager->setCurrentPage($page);

        return $this->render('admin/roles_users.html.twig', [
            'usersWithRoles' => $usersWithRolesData,
            'pager' => $pager,
        ]);
    }
    #[Route('/admin/role', name: 'admin_roles')]
    public function index(UserEntityRepository $userRepository, RedisCacheService $redisCacheService): Response
    {
        $form = $this->createForm(RoleType::class);

        // Get editors for display
        $editors = $userRepository->findByRoleWithQuery(RolesEnum::EDITOR->value, null, 1000, 0);
        $editorsData = $this->enrichUsersWithMetadata($editors, $redisCacheService);

        // Get featured writers for display
        $featuredWriters = $userRepository->findFeaturedWriters();
        $featuredWritersData = $this->enrichUsersWithMetadata($featuredWriters, $redisCacheService);

        // Get muted users for display
        $mutedUsers = $userRepository->findMutedUsers();
        $mutedUsersData = $this->enrichUsersWithMetadata($mutedUsers, $redisCacheService);

        // Get RSS managers for display
        $rssManagers = $userRepository->findRssManagers();
        $rssManagersData = $this->enrichUsersWithMetadata($rssManagers, $redisCacheService);

        return $this->render('admin/roles.html.twig', [
            'form' => $form->createView(),
            'editors' => $editorsData,
            'featuredWriters' => $featuredWritersData,
            'mutedUsers' => $mutedUsersData,
            'rssManagers' => $rssManagersData,
        ]);
    }

    /**
     * Add a role to current user as submitted in a form
     */
    #[Route('/admin/role/add', name: 'admin_roles_add')]
    public function addRole(Request $request, UserEntityRepository $userRepository, EntityManagerInterface $em, TokenStorageInterface $tokenStorage, RedisCacheService $redisCacheService): Response
    {
        // get role from request and add to current user's roles and save to db
        $npub = $this->getUser()->getUserIdentifier();

        $form = $this->createForm(RoleType::class);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            $featuredWriters = $userRepository->findFeaturedWriters();
            $featuredWritersData = $this->enrichUsersWithMetadata($featuredWriters, $redisCacheService);
            return $this->render('admin/roles.html.twig', [
                'form' => $form->createView(),
                'featuredWriters' => $featuredWritersData,
            ]);
        }

        $role = $form->get('role')->getData();

        if (!$role || !str_starts_with($role, 'ROLE_')) {
            $this->addFlash('error', 'Invalid role format');
            return $this->redirectToRoute('admin_roles');
        }

        $user = $userRepository->findOneBy(['npub' => $npub]);
        $user->addRole($role);
        $em->persist($user);
        $em->flush();

        // regenerate token with new roles
        // Refresh the user token after update
        $token = $tokenStorage->getToken();
        if ($token) {
            $token->setUser($user);
            $tokenStorage->setToken($token);
        }

        // add a flash message
        $this->addFlash('success', 'Role added to user');

        $featuredWriters = $userRepository->findFeaturedWriters();
        $featuredWritersData = $this->enrichUsersWithMetadata($featuredWriters, $redisCacheService);

        return $this->render('admin/roles.html.twig', [
            'form' => $form->createView(),
            'featuredWriters' => $featuredWritersData,
        ]);
    }

    /**
     * Remove a role from current user
     */
    #[Route('/admin/role/remove', name: 'admin_roles_remove', methods: ['POST'])]
    public function removeOwnRole(Request $request, UserEntityRepository $userRepository, EntityManagerInterface $em, TokenStorageInterface $tokenStorage): Response
    {
        $npub = $this->getUser()->getUserIdentifier();
        $role = $request->request->get('role');

        if (!$role) {
            $this->addFlash('error', 'Invalid role');
            return $this->redirectToRoute('admin_roles');
        }

        // Prevent removing ROLE_ADMIN from yourself
        if ($role === 'ROLE_ADMIN') {
            $this->addFlash('error', 'Cannot remove ROLE_ADMIN from yourself');
            return $this->redirectToRoute('admin_roles');
        }

        $user = $userRepository->findOneBy(['npub' => $npub]);
        if (!$user) {
            $this->addFlash('error', 'User not found');
            return $this->redirectToRoute('admin_roles');
        }

        $user->removeRole($role);
        $em->flush();

        // Refresh the user token after update
        $token = $tokenStorage->getToken();
        if ($token) {
            $token->setUser($user);
            $tokenStorage->setToken($token);
        }

        $this->addFlash('success', 'Role removed');

        return $this->redirectToRoute('admin_roles');
    }

    #[Route('/admin/featured-writers/add', name: 'admin_featured_writers_add', methods: ['POST'])]
    public function addFeaturedWriter(Request $request, UserEntityRepository $userRepository, EntityManagerInterface $em): Response
    {
        $npub = $request->request->get('npub');

        if (!$npub || !str_starts_with($npub, 'npub1')) {
            $this->addFlash('error', 'Invalid npub format');
            return $this->redirectToRoute('admin_roles');
        }

        $user = $userRepository->findOneBy(['npub' => $npub]);

        if (!$user) {
            // Create user if not exists
            $user = new User();
            $user->setNpub($npub);
            $user->setRoles([RolesEnum::FEATURED_WRITER]);
            $em->persist($user);
            $this->addFlash('success', 'Created new user and added as featured writer');
        } else {
            if ($user->isFeaturedWriter()) {
                $this->addFlash('warning', 'User is already a featured writer');
                return $this->redirectToRoute('admin_roles');
            }
            $user->addRole(RolesEnum::FEATURED_WRITER->value);
            $this->addFlash('success', 'User added as featured writer');
        }

        $em->flush();

        return $this->redirectToRoute('admin_roles');
    }

    #[Route('/admin/featured-writers/remove/{id}', name: 'admin_featured_writers_remove', methods: ['POST'])]
    public function removeFeaturedWriter(int $id, UserEntityRepository $userRepository, EntityManagerInterface $em): Response
    {
        $user = $userRepository->find($id);

        if (!$user) {
            $this->addFlash('error', 'User not found');
            return $this->redirectToRoute('admin_roles');
        }

        $user->removeRole(RolesEnum::FEATURED_WRITER->value);
        $em->flush();

        $this->addFlash('success', 'User removed from featured writers');

        return $this->redirectToRoute('admin_roles');
    }

    #[Route('/admin/editors/add', name: 'admin_editors_add', methods: ['POST'])]
    public function addEditor(Request $request, UserEntityRepository $userRepository, EntityManagerInterface $em): Response
    {
        $npub = $request->request->get('npub');

        if (!$npub || !str_starts_with($npub, 'npub1')) {
            $this->addFlash('error', 'Invalid npub format');
            return $this->redirectToRoute('admin_roles');
        }

        $user = $userRepository->findOneBy(['npub' => $npub]);

        if (!$user) {
            $user = new User();
            $user->setNpub($npub);
            $user->setRoles([RolesEnum::EDITOR->value]);
            $em->persist($user);
            $this->addFlash('success', 'Created new user and added as editor');
        } else {
            if ($user->isEditor()) {
                $this->addFlash('warning', 'User is already an editor');
                return $this->redirectToRoute('admin_roles');
            }
            $user->addRole(RolesEnum::EDITOR->value);
            $this->addFlash('success', 'User added as editor');
        }

        $em->flush();

        return $this->redirectToRoute('admin_roles');
    }

    #[Route('/admin/editors/remove/{id}', name: 'admin_editors_remove', methods: ['POST'])]
    public function removeEditor(int $id, UserEntityRepository $userRepository, EntityManagerInterface $em): Response
    {
        $user = $userRepository->find($id);

        if (!$user) {
            $this->addFlash('error', 'User not found');
            return $this->redirectToRoute('admin_roles');
        }

        $user->removeRole(RolesEnum::EDITOR->value);
        $em->flush();

        $this->addFlash('success', 'User removed from editors');

        return $this->redirectToRoute('admin_roles');
    }

    #[Route('/admin/muted-users/add', name: 'admin_muted_users_add', methods: ['POST'])]
    public function addMutedUser(Request $request, UserEntityRepository $userRepository, EntityManagerInterface $em, MutedPubkeysService $mutedPubkeysService): Response
    {
        $npub = $request->request->get('npub');

        if (!$npub || !str_starts_with($npub, 'npub1')) {
            $this->addFlash('error', 'Invalid npub format');
            return $this->redirectToRoute('admin_roles');
        }

        $user = $userRepository->findOneBy(['npub' => $npub]);

        if (!$user) {
            // Create user if not exists
            $user = new User();
            $user->setNpub($npub);
            $user->setRoles([RolesEnum::MUTED->value]);
            $em->persist($user);
            $this->addFlash('success', 'Created new user and added to muted list');
        } else {
            if ($user->isMuted()) {
                $this->addFlash('warning', 'User is already muted');
                return $this->redirectToRoute('admin_roles');
            }
            $user->addRole(RolesEnum::MUTED->value);
            $this->addFlash('success', 'User added to muted list');
        }

        $em->flush();

        // Refresh the muted pubkeys cache
        $mutedPubkeysService->refreshCache();

        return $this->redirectToRoute('admin_roles');
    }

    #[Route('/admin/muted-users/remove/{id}', name: 'admin_muted_users_remove', methods: ['POST'])]
    public function removeMutedUser(int $id, UserEntityRepository $userRepository, EntityManagerInterface $em, MutedPubkeysService $mutedPubkeysService): Response
    {
        $user = $userRepository->find($id);

        if (!$user) {
            $this->addFlash('error', 'User not found');
            return $this->redirectToRoute('admin_roles');
        }

        $user->removeRole(RolesEnum::MUTED->value);
        $em->flush();

        // Refresh the muted pubkeys cache
        $mutedPubkeysService->refreshCache();

        $this->addFlash('success', 'User removed from muted list');

        return $this->redirectToRoute('admin_roles');
    }

    #[Route('/admin/rss-managers/add', name: 'admin_rss_managers_add', methods: ['POST'])]
    public function addRssManager(Request $request, UserEntityRepository $userRepository, EntityManagerInterface $em): Response
    {
        $npub = $request->request->get('npub');

        if (!$npub || !str_starts_with($npub, 'npub1')) {
            $this->addFlash('error', 'Invalid npub format');
            return $this->redirectToRoute('admin_roles');
        }

        $user = $userRepository->findOneBy(['npub' => $npub]);

        if (!$user) {
            $user = new User();
            $user->setNpub($npub);
            $user->setRoles([RolesEnum::RSS->value]);
            $em->persist($user);
            $this->addFlash('success', 'Created new user and added as RSS manager');
        } else {
            if ($user->isRssManager()) {
                $this->addFlash('warning', 'User is already an RSS manager');
                return $this->redirectToRoute('admin_roles');
            }
            $user->addRole(RolesEnum::RSS->value);
            $this->addFlash('success', 'User added as RSS manager');
        }

        $em->flush();

        return $this->redirectToRoute('admin_roles');
    }

    #[Route('/admin/rss-managers/remove/{id}', name: 'admin_rss_managers_remove', methods: ['POST'])]
    public function removeRssManager(int $id, UserEntityRepository $userRepository, EntityManagerInterface $em): Response
    {
        $user = $userRepository->find($id);

        if (!$user) {
            $this->addFlash('error', 'User not found');
            return $this->redirectToRoute('admin_roles');
        }

        $user->removeRole(RolesEnum::RSS->value);
        $em->flush();

        $this->addFlash('success', 'User removed from RSS managers');

        return $this->redirectToRoute('admin_roles');
    }

    #[Route('/admin/user/{id}/remove-role', name: 'admin_user_role_remove', methods: ['POST'])]
    public function removeUserRole(int $id, Request $request, UserEntityRepository $userRepository, EntityManagerInterface $em, MutedPubkeysService $mutedPubkeysService): Response
    {
        $user = $userRepository->find($id);

        if (!$user) {
            $this->addFlash('error', 'User not found');
            return $this->redirectToRoute('admin_roles');
        }

        $role = $request->request->get('role');

        if (!$role || !str_starts_with($role, 'ROLE_')) {
            $this->addFlash('error', 'Invalid role');
            return $this->redirectToRoute('admin_roles');
        }

        if ($role === 'ROLE_ADMIN') {
            $this->addFlash('error', 'Cannot remove ROLE_ADMIN from another user via this action');
            return $this->redirectToRoute('admin_roles');
        }

        $user->removeRole($role);
        $em->flush();

        // Refresh muted pubkeys cache if muted role was removed
        if ($role === RolesEnum::MUTED->value) {
            $mutedPubkeysService->refreshCache();
        }

        $this->addFlash('success', sprintf('Removed %s from user', $role));

        return $this->redirectToRoute('admin_roles');
    }

    /**
     * Enrich user array with Nostr metadata
     * @param User[] $users
     * @return array
     */
    private function enrichUsersWithMetadata(array $users, RedisCacheService $redisCacheService): array
    {
        if (empty($users)) {
            return [];
        }

        $hexPubkeys = [];
        $npubToHex = [];
        foreach ($users as $user) {
            $npub = $user->getNpub();
            if (str_starts_with(strtolower(trim((string) ($npub))), 'npub1')) {
                $hex = (static function (string $npub): string { $npub = strtolower(trim($npub)); if (str_starts_with($npub, 'nostr:')) { $npub = substr($npub, 6); } return PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub'); })((string) ($npub));
                $hexPubkeys[] = $hex;
                $npubToHex[$npub] = $hex;
            }
        }

        $metadataMap = [];
        if (!empty($hexPubkeys)) {
            $metadataMap = $redisCacheService->getMultipleMetadata($hexPubkeys, refreshOnMiss: false);
        }

        $result = [];
        foreach ($users as $user) {
            $npub = $user->getNpub();
            $hex = $npubToHex[$npub] ?? null;
            $metadata = $hex ? ($metadataMap[$hex] ?? null) : null;
            $result[] = [
                'user' => $user,
                'npub' => $npub,
                'metadata' => $metadata ? $metadata->toStdClass() : null, // Convert to stdClass for template compatibility
            ];
        }

        return $result;
    }
}
