<?php

declare(strict_types=1);

namespace App\Controller\Newsroom;

use App\Entity\MerchantWallet;
use App\Entity\PaidRoom;
use App\Entity\RoomAdmission;
use App\Helper\NavigationBuilderTrait;
use App\Repository\RoomAdmissionRepository;
use App\Repository\EventRepository;
use App\Service\Commerce\NwcClient;
use App\Service\Commerce\NwcCredentialCipher;
use App\Service\Commerce\PaidRoomListingBuilder;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrKeyService;
use App\Service\Nostr\RelayPublishResult;
use App\Service\Nostr\UserRelayListService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/paid-rooms', name: 'paid_rooms_')]
final class PaidRoomsController extends AbstractController
{
    use NavigationBuilderTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NostrKeyService $keys,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(EventRepository $events): Response
    {
        $owner = $this->owner();
        $wallet = $this->em->getRepository(MerchantWallet::class)->findOneBy(['ownerPubkey' => $owner]);
        $rooms = $this->em->getRepository(PaidRoom::class)->findBy(['ownerPubkey' => $owner], ['id' => 'DESC']);
        $signedCoordinates = $events->findSignedRoomCoordinates(
            array_map(static fn (PaidRoom $room) => $room->getListingCoordinate(), $rooms)
        );
        $changed = false;
        foreach ($rooms as $room) {
            if ($room->getPublishedAt() === null && isset($signedCoordinates[$room->getListingCoordinate()])) {
                $room->markPublished();
                $changed = true;
            }
        }
        if ($changed) {
            $this->em->flush();
        }
        /** @var RoomAdmissionRepository $admissions */
        $admissions = $this->em->getRepository(RoomAdmission::class);
        $applicants = $admissions->findPaidByOwner($owner);

        return $this->privateResponse($this->render('paid_rooms/index.html.twig', [
            'newsroomNav' => $this->buildNewsroomNav(),
            'wallet' => $wallet,
            'rooms' => $rooms,
            'applicants' => $applicants,
        ]));
    }

    #[Route('/wallet', name: 'wallet', methods: ['POST'])]
    public function wallet(Request $request, NwcClient $nwc, NwcCredentialCipher $cipher): Response
    {
        $owner = $this->owner();
        $this->requireCsrf('paid_rooms_wallet', $request->request->getString('_token'));
        // Keep the original credentials available for reconciliation of existing invoices.
        if ($this->em->getRepository(MerchantWallet::class)->findOneBy(['ownerPubkey' => $owner]) !== null) {
            throw $this->createAccessDeniedException();
        }
        $uri = trim($request->request->getString('nwc_uri'));
        if ($uri === '' || strlen($uri) > 4096) {
            $this->flash('paid_rooms.wallet_invalid');
            return $this->redirectToRoute('paid_rooms_index');
        }
        try {
            $nwc->checkCapabilities($uri);
            $wallet = new MerchantWallet($owner, $cipher->encrypt($uri), 'connected');
            $this->em->persist($wallet);
            $this->em->flush();
            $this->flash('paid_rooms.wallet_saved');
        } catch (\Throwable) {
            // Do not surface or log wallet URIs or provider error messages.
            $this->flash('paid_rooms.wallet_failed');
        }
        return $this->redirectToRoute('paid_rooms_index');
    }

    #[Route('/new', name: 'create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $owner = $this->owner();
        $this->requireCsrf('paid_rooms_create', $request->request->getString('_token'));
        $title = trim($request->request->getString('title'));
        $reference = trim($request->request->getString('group_reference'));
        $terms = trim($request->request->getString('terms'));
        $rawPrice = $request->request->getString('price_sats');
        if ($title === '' || strlen($title) > 255
            || $reference === '' || strlen($reference) > 4096 || strlen($terms) > 10000
            || stripos($reference, 'nostr+walletconnect:') !== false || stripos($reference, 'nostrwalletconnect:') !== false
            || !ctype_digit($rawPrice) || strlen($rawPrice) > 16
            || (int) $rawPrice > 2_100_000_000_000_000) {
            $this->flash('paid_rooms.room_invalid');
            return $this->redirectToRoute('paid_rooms_index');
        }
        $wallet = $this->em->getRepository(MerchantWallet::class)->findOneBy(['ownerPubkey' => $owner]);
        if ((int) $rawPrice > 0 && (!$wallet instanceof MerchantWallet || $wallet->getConnectionStatus() !== 'connected')) {
            $this->flash('paid_rooms.wallet_required_for_paid');
            return $this->redirectToRoute('paid_rooms_index');
        }
        $identifier = $this->uniqueIdentifier($owner, $title);
        $coordinate = '30402:' . $owner . ':' . $identifier;
        $room = new PaidRoom($owner, $coordinate, $reference, (int) $rawPrice, $terms, $title);
        $this->em->persist($room);
        $this->em->flush();
        return $this->redirectToRoute('paid_rooms_listing', ['id' => $room->getId()]);
    }

    private function uniqueIdentifier(string $owner, string $title): string
    {
        $identifier = strtolower($title);
        $identifier = preg_replace('/[^a-z0-9]+/i', '-', $identifier) ?? '';
        $identifier = trim($identifier, '-');
        if ($identifier === '') {
            $identifier = 'room';
        }
        $identifier = substr($identifier, 0, 100);
        $identifier = trim($identifier, '-');
        $base = $identifier !== '' ? $identifier : 'room';
        $rooms = $this->em->getRepository(PaidRoom::class);
        $candidate = $base;
        for ($suffix = 2; $suffix < 10000; ++$suffix) {
            if ($rooms->findOneBy(['listingCoordinate' => '30402:' . $owner . ':' . $candidate]) === null) {
                return $candidate;
            }
            $suffixText = '-' . $suffix;
            $candidate = substr($base, 0, 100 - strlen($suffixText)) . $suffixText;
        }
        throw new \RuntimeException('Could not generate a unique room identifier.');
    }

    #[Route('/applicant/{id}/fulfilment', name: 'fulfilment', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function fulfilment(int $id, Request $request): Response
    {
        $owner = $this->owner();
        $this->requireCsrf('paid_rooms_fulfilment_' . $id, $request->request->getString('_token'));
        $admission = $this->em->getRepository(RoomAdmission::class)->find($id);
        if (!$admission instanceof RoomAdmission || $admission->getRoom()->getOwnerPubkey() !== $owner
            || !in_array($admission->getPaymentStatus(), ['settled', 'duplicate_settled'], true)) {
            throw $this->createNotFoundException();
        }
        $state = $request->request->getString('status');
        if (!in_array($state, ['awaiting', 'approved', 'rejected'], true)) {
            throw $this->createAccessDeniedException();
        }
        $admission->setFulfilmentStatus($state);
        $this->em->flush();
        return $this->redirectToRoute('paid_rooms_index');
    }

    #[Route('/{id}/listing', name: 'listing', requirements: ['id' => '\\d+'], methods: ['GET', 'POST'])]
    public function listing(int $id, Request $request, PaidRoomListingBuilder $builder, EventRepository $events): Response
    {
        $room = $this->ownedRoom($id);
        if (!$room->isActive()) {
            throw $this->createNotFoundException();
        }
        $signedCoordinates = $events->findSignedRoomCoordinates([$room->getListingCoordinate()]);
        if ($room->getPublishedAt() === null && isset($signedCoordinates[$room->getListingCoordinate()])) {
            $room->markPublished();
            $this->em->flush();
        }
        $draft = null;
        if ($request->isMethod('POST')) {
            $this->requireCsrf('paid_rooms_listing_' . $id, $request->request->getString('_token'));
            $title = trim($request->request->getString('title'));
            $description = trim($request->request->getString('description'));
            if ($title === '' || strlen($title) > 255 || strlen($description) > 10000
                || $this->containsPrivateData($room, $title, $description)) {
                $this->flash('paid_rooms.listing_invalid');
            } else {
                try {
                    $room->setTitle($title);
                    $room->setDescription($description);
                    $this->em->flush();
                    $draft = $builder->build($this->identifier($room), $title, $description, $room->getPriceSats(), $this->checkoutUrl($request, $room, $id), $room->getPriceSats() === 0 ? $room->getGroupReference() : null);
                } catch (\InvalidArgumentException) {
                    $this->flash('paid_rooms.listing_https_required');
                }
            }
        }
        return $this->privateResponse($this->render('paid_rooms/listing.html.twig', [
            'newsroomNav' => $this->buildNewsroomNav(), 'room' => $room, 'draft' => $draft,
            'ownerPubkey' => $room->getOwnerPubkey(),
        ]));
    }

    #[Route('/{id}/publish', name: 'publish', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function publish(int $id, Request $request, PaidRoomListingBuilder $builder, NostrEventVerifier $verifier, UserRelayListService $relays, NostrClient $client): JsonResponse
    {
        $room = $this->ownedRoom($id);
        $this->requireCsrf('paid_rooms_publish_' . $id, $request->headers->get('X-CSRF-Token', ''));
        if (!$room->isActive()) {
            throw $this->createNotFoundException();
        }
        try {
            $payload = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR);
            $signed = $payload['event'] ?? null;
            if (!is_array($signed) || ($signed['pubkey'] ?? null) !== $room->getOwnerPubkey()
                || !is_string($signed['content'] ?? null) || strlen($signed['content']) > 10000
                || !is_array($signed['tags'] ?? null) || !is_int($signed['created_at'] ?? null)
                || abs(time() - $signed['created_at']) > 300) {
                throw new \InvalidArgumentException();
            }
            $title = $signed['tags'][1][1] ?? null;
            if (!is_string($title) || trim($title) === '' || strlen($title) > 255) {
                throw new \InvalidArgumentException();
            }
            if ($this->containsPrivateData($room, $title, $signed['content'])) {
                throw new \InvalidArgumentException();
            }
            $expected = $builder->build($this->identifier($room), $title, $signed['content'], $room->getPriceSats(), $this->checkoutUrl($request, $room, $id), $room->getPriceSats() === 0 ? $room->getGroupReference() : null);
            if (($signed['kind'] ?? null) !== $expected['kind'] || $signed['tags'] !== $expected['tags']) {
                throw new \InvalidArgumentException();
            }
            $event = $verifier->fromArray($signed);
            if (!$verifier->verify($event)) {
                throw new \InvalidArgumentException();
            }
            $results = $client->publishEvent($event, $relays->getRelaysForPublishing($room->getOwnerPubkey()), 10);
            $success = count(array_filter($results, static fn ($result) => RelayPublishResult::isSuccessful($result))) > 0;
            if ($success) {
                $room->markPublished();
                $this->em->flush();
            }
            return new JsonResponse(
                ['success' => $success, 'error' => $success ? null : 'No relay accepted the listing'],
                $success ? 200 : 502,
                ['Cache-Control' => 'no-store']
            );
        } catch (\Throwable $e) {
            $error = $e instanceof \InvalidArgumentException
                ? 'The listing did not match the signed draft'
                : 'The signed listing could not be validated';
            return new JsonResponse(['success' => false, 'error' => $error], 400, ['Cache-Control' => 'no-store']);
        }
    }

    private function owner(): string
    {
        $user = $this->getUser();
        if ($user === null) {
            throw $this->createAccessDeniedException();
        }
        try {
            return $this->keys->convertToHex($user->getUserIdentifier());
        } catch (\Throwable) {
            throw $this->createAccessDeniedException();
        }
    }

    private function ownedRoom(int $id): PaidRoom
    {
        $owner = $this->owner();
        $room = $this->em->getRepository(PaidRoom::class)->findOneBy(['id' => $id, 'ownerPubkey' => $owner]);
        if (!$room instanceof PaidRoom) {
            throw $this->createNotFoundException();
        }
        return $room;
    }

    private function requireCsrf(string $id, string $token): void
    {
        if (!$this->isCsrfTokenValid($id, $token)) {
            throw $this->createAccessDeniedException();
        }
    }

    private function checkoutUrl(Request $request, PaidRoom $room, int $id): string
    {
        $path = $room->getPriceSats() === 0
            ? '/api/rooms/' . $id . '/cordn'
            : '/api/admissions?room=' . $id;
        return $request->getSchemeAndHttpHost() . $path;
    }

    private function identifier(PaidRoom $room): string
    {
        return explode(':', $room->getListingCoordinate(), 3)[2];
    }

    private function containsPrivateData(PaidRoom $room, string $title, string $description): bool
    {
        foreach ([$title, $description] as $text) {
            if (str_contains($text, $room->getGroupReference()) || stripos($text, 'cordn1') !== false
                || stripos($text, 'nostr+walletconnect:') !== false
                || stripos($text, 'nostrwalletconnect:') !== false) {
                return true;
            }
        }
        return false;
    }

    private function flash(string $key): void
    {
        $this->addFlash('notice', $this->translator->trans($key));
    }

    private function privateResponse(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        return $response;
    }
}
