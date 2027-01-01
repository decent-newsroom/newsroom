<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\PaidRoomRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class RoomMarketplaceController extends AbstractController
{
    #[Route('/chatrooms', name: 'room_marketplace', methods: ['GET'])]
    public function index(PaidRoomRepository $rooms): Response
    {
        $response = $this->render('room_marketplace/index.html.twig', [
            'rooms' => $rooms->findMarketplaceListings(),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
