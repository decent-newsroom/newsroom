<?php

declare(strict_types=1);

namespace App\Controller\Reader;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class RetiredRelayFeedController
{
    #[Route('/relay-feed', name: 'retired_relay_feed', condition: "request.getPathInfo() == '/relay-feed'", priority: 100)]
    #[Route('/relay-feed/', name: 'retired_relay_feed_slash', condition: "request.getPathInfo() == '/relay-feed/'", priority: 100)]
    #[Route('/relay-feed/{path}', name: 'retired_relay_feed_path', requirements: ['path' => '.+'], priority: 100)]
    public function __invoke(): Response
    {
        return new Response('', Response::HTTP_GONE, ['Cache-Control' => 'no-store']);
    }
}
