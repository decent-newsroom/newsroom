<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Service\Cache\RedisCacheService;
use App\Service\Nostr\NostrKeyService;
use App\Service\ProfileUpdateDispatcher;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\UserMuteListService;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ProfileMetadataController extends AbstractController
{
    #[Route('/api/profile-metadata/{npub}', name: 'profile_metadata', methods: ['GET', 'POST'])]
    public function __invoke(string $npub, Request $request, RedisCacheService $cache, ProfileUpdateDispatcher $dispatcher, ContentAuthorAccessPolicy $authors, UserMuteListService $mutes, NostrKeyService $keys): Response
    {
        $key = PublicKey::fromBech32(strtolower($npub));
        if ($key === null || $authors->isSuppressed($npub)) {
            throw $this->createNotFoundException();
        }
        $pubkey = $key->toHex();
        $viewer = $this->getUser();
        if ($viewer !== null && in_array($pubkey, $mutes->getMutedPubkeysStrict($keys->convertToHex($viewer->getUserIdentifier())), true)) {
            throw $this->createNotFoundException();
        }

        if ($request->isMethod('POST') && !$this->isCsrfTokenValid('profile_metadata', $request->headers->get('X-CSRF-Token'))) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }

        $metadata = $cache->getMetadata($pubkey, false);
        if ($metadata->isFallback($pubkey)) {
            if ($request->isMethod('POST')) {
                $dispatcher->dispatch($pubkey);
            }
            return new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'private, no-store']);
        }

        return $this->render('partial/_author-section.html.twig', [
            'author' => $metadata->toStdClass(), 'npub' => $npub, 'pubkey' => $pubkey,
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }
}
