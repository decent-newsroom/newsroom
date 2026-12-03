<?php

declare(strict_types=1);

namespace App\Service;

use App\Factory\ArticleFactory;
use App\Service\Cache\RedisViewStore;
use App\Service\Graph\EventIngestionListener;
use App\Service\Nostr\AuthorIngestionGate;
use App\Util\CommonMark\Converter;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;

/**
 * Reuses article projection without scheduling profile fetches or resolving
 * Markdown embeds over the network.
 */
class BrowserArticleProjector
{
    private readonly ArticleEventProjector $projector;

    public function __construct(
        ArticleFactory $factory,
        ManagerRegistry $registry,
        LoggerInterface $logger,
        private readonly Converter $converter,
        UserRolePromoter $promoter,
        EventIngestionListener $graph,
        ReplaceableEventCleanupService $cleanup,
        RedisViewStore $views,
        AuthorIngestionGate $authors,
    ) {
        $noFetchDispatcher = new class extends ProfileUpdateDispatcher {
            public function __construct() {}
            public function dispatch(string $pubkeyHex, array $relayHints = []): bool { return false; }
            /** @param string[] $pubkeyHexList */
            public function dispatchBatch(array $pubkeyHexList): int { return 0; }
        };
        $this->projector = new ArticleEventProjector(
            $factory, $registry, $logger, $converter, $noFetchDispatcher,
            $promoter, $graph, $cleanup, $views, $authors,
        );
    }

    public function project(object $event): void
    {
        $this->converter->withLocalRendering(
            fn () => $this->projector->projectArticleFromEvent($event, 'browser-enrichment'),
        );
    }
}
