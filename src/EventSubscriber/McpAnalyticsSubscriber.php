<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Service\Admin\McpAnalytics;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

class McpAnalyticsSubscriber implements EventSubscriberInterface
{
    private const OPERATIONS = [
        'GET /internal/api/articles/search' => 'search_articles',
        'GET /internal/api/articles/get' => 'get_article',
        'GET /internal/api/articles/latest' => 'list_latest',
        'GET /internal/api/articles/by-author' => 'list_by_author',
        'GET /internal/api/articles/by-topic' => 'list_by_topic',
        'GET /internal/api/articles/topics' => 'list_topics',
        'POST /books/api/publications/search' => 'search_books',
        'POST /books/api/publications/sections/search' => 'search_book_sections',
    ];

    public function __construct(
        private readonly McpAnalytics $analytics,
        #[Autowire('%internal_api.token%')]
        private readonly string $internalApiToken,
        // Only the standalone Books kernel provides this setting.
        private readonly ?string $booksRedisHost = null,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onRequest', 30],
            KernelEvents::RESPONSE => ['onResponse', -100],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $isMcp = $request->headers->get('X-Newsroom-Client') === 'mcp'
            && $this->internalApiToken !== ''
            && hash_equals($this->internalApiToken, (string) $request->headers->get('X-Internal-Token', ''));

        if ($this->booksRedisHost !== null) {
            if ($this->booksRedisHost === '' || !in_array($request->getMethod(), ['GET', 'POST'], true)) {
                return;
            }
            $operation = McpAnalytics::BOOK_ROUTES[$request->attributes->get('_route')] ?? null;
            if ($operation !== null) {
                $attributed = $isMcp && in_array($operation, McpAnalytics::OPERATIONS, true);
                $request->attributes->set('_mcp_analytics', [$operation, hrtime(true), $attributed]);
            }

            return;
        }

        if (!$isMcp) {
            return;
        }

        $operation = self::OPERATIONS[$request->getMethod() . ' ' . $request->getPathInfo()] ?? null;
        if ($operation === null && $request->isMethod('GET')
            && preg_match('#^/books/api/events/[^/]+$#D', $request->getPathInfo()) === 1) {
            $operation = 'get_book';
        }
        if ($operation !== null) {
            $request->attributes->set('_mcp_analytics', [$operation, hrtime(true), true]);
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $this->record($event->getRequest(), $event->getResponse()->getStatusCode());
    }

    public function onTerminate(TerminateEvent $event): void
    {
        $this->record($event->getRequest(), $event->getResponse()->getStatusCode());
    }

    private function record(Request $request, int $status): void
    {
        $sample = $request->attributes->get('_mcp_analytics');
        if ($sample === null) {
            return;
        }
        $request->attributes->remove('_mcp_analytics');
        [$operation, $startedAt, $attributed] = $sample;
        $durationUs = (int) ((hrtime(true) - $startedAt) / 1000);
        if ($attributed) {
            $this->analytics->record($operation, $status, $durationUs);
        } else {
            $this->analytics->recordOtherBookRequest($operation, $status, $durationUs);
        }
    }
}
