<?php

declare(strict_types=1);

namespace App\Twig\Components\Atoms;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Keeps the sidebar unavailable until trusted local Essayist data exists.
 */
#[AsTwigComponent]
final class LatestEssayistArticles
{
    /** Retained for existing component invocations while the feed is unavailable. */
    public int $limit = 2;
}
