<?php

declare(strict_types=1);

namespace App\Api\Books\Http;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

#[Exclude]
final class BooksApiRateLimitSubscriber implements EventSubscriberInterface
{
    private const EXPENSIVE_ROUTES = [
        'books_api_publication_sections_search',
        'books_api_publications_recommendations',
    ];

    public function __construct(
        private readonly BooksApiRateLimiter $limiter,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // The router has attached the matched operation before this listener runs.
        return [KernelEvents::REQUEST => 'onRequest'];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        if ($request->isMethod('OPTIONS') || !is_string($route) || !str_starts_with($route, 'books_api_')) {
            return;
        }

        $clientIp = $request->getClientIp() ?? '';
        $expensive = in_array($route, self::EXPENSIVE_ROUTES, true);
        try {
            $retryAfter = $this->limiter->consume($clientIp, $expensive);
        } catch (\RuntimeException|\JsonException $exception) {
            $this->logger->error('Books API rate-limit storage failed.', ['reason' => $exception->getMessage()]);
            $event->setResponse(new JsonResponse(
                ['error' => 'Service unavailable', 'details' => ['Books API is temporarily unavailable']],
                Response::HTTP_SERVICE_UNAVAILABLE,
                ['Cache-Control' => 'no-store'],
            ));

            return;
        }

        if ($retryAfter > 0) {
            $event->setResponse(new JsonResponse(
                ['error' => 'Too many requests'],
                Response::HTTP_TOO_MANY_REQUESTS,
                [
                    'Retry-After' => (string) $retryAfter,
                    'Cache-Control' => 'no-store',
                    'Access-Control-Expose-Headers' => 'Retry-After',
                ],
            ));
        }
    }
}
