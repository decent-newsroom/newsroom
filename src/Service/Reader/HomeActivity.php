<?php

declare(strict_types=1);

namespace App\Service\Reader;

use App\Dto\EventWorkspace\EventPresentation;
use App\Service\EventWorkspace\EventWorkspaceScopePolicy;

/** Shared selection rules for the background relay query and the home sidebar. */
final class HomeActivity
{
    public const MAX_AGE = 86400;

    public static function isRecent(?int $createdAt, int $now): bool
    {
        return $createdAt !== null && $createdAt >= $now - self::MAX_AGE && $createdAt <= $now;
    }

    public static function isPublicExcerpt(string $content, array $tags): bool
    {
        return trim($content) !== '' && !EventWorkspaceScopePolicy::isScopedInteraction($tags)
            && !EventPresentation::hasSensitiveTagEvidence($tags);
    }

    /** Match the comment viewer's first uppercase NIP-22 root, never a reply's parent. */
    public static function articleRoot(array $tags): ?string
    {
        foreach ($tags as $tag) {
            if (!is_array($tag) || !in_array($tag[0] ?? null, ['A', 'E', 'I'], true)) {
                continue;
            }

            return $tag[0] === 'A' && is_string($tag[1] ?? null)
                && preg_match('/^30023:[0-9a-f]{64}:/D', $tag[1]) === 1 ? $tag[1] : null;
        }

        return null;
    }
}
