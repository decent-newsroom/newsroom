<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Repository\PaidRoomRepository;
use App\Repository\RoomAdmissionRepository;
use App\Security\Nip98RequestAuthenticator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final readonly class CordnRoomReferenceController
{
    public function __construct(
        private Nip98RequestAuthenticator $auth,
        private PaidRoomRepository $rooms,
        private RoomAdmissionRepository $admissions,
    ) {}

    #[Route('/api/rooms/{id}/cordn', name: 'api_room_cordn_reference', requirements: ['id' => '\\d+'], methods: ['GET'])]
    public function __invoke(Request $request, int $id): JsonResponse
    {
        try {
            $buyer = $this->auth->authenticate($request);
        } catch (\InvalidArgumentException) {
            return $this->json(['error' => 'Invalid authorization'], 401);
        } catch (\Throwable) {
            return $this->json(['error' => 'Authentication unavailable'], 503);
        }

        $room = $this->rooms->find($id);
        if ($room === null || ($room->getPriceSats() === 0 && !$room->isActive())
            || ($room->getPriceSats() > 0 && !$this->admissions->hasPaidForRoom($room, $buyer))) {
            return $this->json(['error' => 'Room not found or admission unavailable'], 404);
        }

        return $this->json([
            'listing_coordinate' => $room->getListingCoordinate(),
            'group_reference' => $room->getGroupReference(),
            'access' => $room->getPriceSats() === 0 ? 'free' : 'paid',
        ]);
    }

    /** @param array<string, mixed> $data */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store', 'Vary' => 'Authorization']);
    }
}
