<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\PaidRoomRepository;
use App\Repository\EventRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class RoomMarketplaceController extends AbstractController
{
    #[Route('/chatrooms', name: 'room_marketplace', methods: ['GET'])]
    public function index(PaidRoomRepository $rooms, EventRepository $events): Response
    {
        $marketplaceRooms = $rooms->findMarketplaceListings();
        $signedCoordinates = $events->findSignedRoomCoordinates(
            array_map(static fn ($room) => $room->getListingCoordinate(), $marketplaceRooms)
        );
        $marketplaceRooms = array_values(array_filter(
            $marketplaceRooms,
            static fn ($room) => isset($signedCoordinates[$room->getListingCoordinate()])
        ));
        $response = $this->render('room_marketplace/index.html.twig', [
            'rooms' => $marketplaceRooms,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
