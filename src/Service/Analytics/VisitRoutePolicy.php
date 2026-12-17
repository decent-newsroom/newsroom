<?php

declare(strict_types=1);

namespace App\Service\Analytics;

/** Shared route classification for captured visits and generic page-view reports. */
final class VisitRoutePolicy
{
    /** Literal roots: a root matches itself and slash descendants only. */
    public const EXCLUDED_PATHS = [
        '/_profiler', '/_wdt', '/_components', '/admin', '/robots.txt', '/.well-known',
        '/assets', '/icons', '/fonts', '/themes', '/unfold-themes',
        '/unfold/api/interactions', '/editor/markdown/preview', '/article-editor/preview',
        '/article-editor/recovery', '/preview', '/essayist/home/keepalive',
        '/home/stream', '/home/recent-activity', '/home/tab', '/essayist/home/tab',
        '/discover', '/relay-feed', '/multimedia/tab', '/bookshelf/featured/preview',
        '/comments/publish', '/highlights/publish', '/tabular-data/publish',
    ];

    /** API requests remain available as raw visits, but aren't generic page views. */
    public const API_PATHS = ['/api', '/internal/api', '/books/api', '/zap/invoice-generated'];

    /** Only * is a wildcard. Keep article slugs such as /d/comments countable. */
    private const FRAGMENTS = [
        '/mag/*/front-article-frame', '/mag/*/chapters-frame', '/mag/*/categories-frame',
        '/chapter/*/parent', '/*/media/load-more',
        '/p/*/d/*/aside', '/p/*/d/*/list-nav', '/p/*/d/*/comments',
        '/p/*/d/*/highlights', '/p/*/d/*/related',
        '/p/*/d-empty/aside', '/p/*/d-empty/list-nav', '/p/*/d-empty/comments',
        '/p/*/d-empty/highlights', '/p/*/d-empty/related',
    ];

    public static function isExcluded(string $path): bool
    {
        if (self::matchesPath($path, self::EXCLUDED_PATHS)) {
            return true;
        }
        foreach (self::FRAGMENTS as $pattern) {
            if (fnmatch($pattern, $path)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> PostgreSQL LIKE patterns for historical traffic. */
    public static function pageExclusions(): array
    {
        $patterns = [];
        foreach ([...self::API_PATHS, ...self::EXCLUDED_PATHS] as $path) {
            $literal = str_replace('_', '\\_', $path);
            $patterns[] = $literal;
            $patterns[] = $literal . '/%';
        }
        foreach (self::FRAGMENTS as $pattern) {
            $patterns[] = str_replace('*', '%', $pattern);
        }

        return $patterns;
    }

    public static function matchesPath(string $path, array $roots): bool
    {
        foreach ($roots as $root) {
            if ($path === $root || str_starts_with($path, $root . '/')) {
                return true;
            }
        }

        return false;
    }
}
