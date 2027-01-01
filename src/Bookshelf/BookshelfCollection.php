<?php

declare(strict_types=1);

namespace App\Bookshelf;

use App\Dto\EventWorkspace\EventPresentation;
use App\Entity\Event;
use App\Enum\KindsEnum;
use App\Service\EventWorkspace\EventWorkspaceScopePolicy;
use DecentNewsroom\BookshelfBundle\Service\Bookshelf\BookshelfDirectoryService;

/** Custom My Books-compatible directories. The signed d tag is the shelf name. */
final class BookshelfCollection
{
    public static function isShelf(Event $event): bool
    {
        return self::identifier($event) !== null;
    }

    public static function identifier(Event $event): ?string
    {
        return $event->getKind() === KindsEnum::DIRECTORY->value && $event->getContent() === ''
            ? self::identifierFromTags($event->getTags())
            : null;
    }

    /** Display label only: the d tag remains the shelf's identity. */
    public static function title(Event $shelf): string
    {
        foreach (['title', 'name'] as $name) {
            foreach ($shelf->getTags() as $tag) {
                if (($tag[0] ?? null) === $name && is_string($tag[1] ?? null) && trim($tag[1]) !== '') {
                    return trim($tag[1]);
                }
            }
        }

        return self::identifier($shelf) ?? '';
    }

    /** New unidentified roots are hidden from Reading Nook; existing ones stay editable. */
    public static function isReservedForCreation(string $identifier): bool
    {
        return strtolower(trim($identifier)) === 'root';
    }

    /** @param array<array-key, mixed> $tags */
    public static function identifierFromTags(array $tags): ?string
    {
        if (!array_is_list($tags)) {
            return null;
        }
        $identifier = null;
        $items = 0;
        foreach ($tags as $tag) {
            if (!is_array($tag) || !array_is_list($tag) || $tag === []) {
                return null;
            }
            foreach ($tag as $value) {
                if (!is_string($value) || str_contains($value, "\0")) {
                    return null;
                }
            }
            if ($tag[0] === 'd') {
                if ($identifier !== null || trim($tag[1] ?? '') === '' || mb_strlen($tag[1]) > 512
                    || $tag[1] === BookshelfDirectoryService::IDENTIFIER) {
                    return null;
                }
                $identifier = $tag[1];
            } elseif ($tag[0] === 'a' || $tag[0] === 'e') {
                if (++$items > BookshelfDirectoryService::MAX_ITEMS || !self::validReference($tag)) {
                    return null;
                }
            }
        }
        if (EventWorkspaceScopePolicy::isScopedDirectory($tags) || EventPresentation::hasSensitiveTagEvidence($tags)) {
            return null;
        }

        return $identifier;
    }

    /** @param list<string> $tag */
    private static function validReference(array $tag): bool
    {
        $relay = $tag[2] ?? '';
        if ($relay !== '' && (filter_var($relay, FILTER_VALIDATE_URL) === false
            || !in_array(strtolower((string) parse_url($relay, PHP_URL_SCHEME)), ['ws', 'wss'], true))) {
            return false;
        }
        if (($tag[3] ?? '') !== '' && preg_match('/^[a-f0-9]{64}$/iD', $tag[3]) !== 1) {
            return false;
        }

        return $tag[0] === 'e'
            ? preg_match('/^[a-f0-9]{64}$/iD', $tag[1] ?? '') === 1
            : preg_match('/^30040:[a-f0-9]{64}:.+$/isD', $tag[1] ?? '') === 1;
    }

    /**
     * The browser may create a shelf, append a book or remove one occurrence.
     * Keep all other signed tags (including unknown metadata) byte-for-byte.
     *
     * @param list<list<string>> $tags Already validated by identifierFromTags()
     */
    public static function allowsChange(?Event $current, array $tags): bool
    {
        if ($current === null) {
            if ($tags[0][0] !== 'd' || count($tags[0]) !== 2) {
                return false;
            }
            if (count($tags) === 1) {
                return true;
            }
            if (count($tags) === 2
                && ($tags[1][0] ?? null) === 'title'
                && count($tags[1]) === 2
                && trim($tags[1][1]) !== '') {
                return true;
            }
            $before = [$tags[0]];
            if (($tags[1][0] ?? null) === 'title' && count($tags[1]) === 2) {
                $before[] = $tags[1];
            } else {
                $before = [$tags[0]];
            }
        } else {
            $before = $current->getTags();
        }

        if (count($tags) === count($before) + 1) {
            $book = array_pop($tags);
            // parsed_reference.target_d_tag holds at most 512 characters.
            if ($before !== $tags || $book[0] !== 'a' || count($book) > 4
                || mb_strlen(explode(':', $book[1], 3)[2]) > 512) {
                return false;
            }
            foreach ($before as $tag) {
                if (($tag[0] === 'a' && self::coordinate($tag[1]) === self::coordinate($book[1]))
                    || ($tag[0] === 'e' && strcasecmp($tag[1], $book[3] ?? '') === 0)) {
                    return false;
                }
            }

            return true;
        }
        if (count($tags) === count($before) - 1) {
            foreach ($before as $position => $tag) {
                if ($tag !== ($tags[$position] ?? null)) {
                    array_splice($before, $position, 1);

                    return in_array($tag[0], ['a', 'e'], true) && $before === $tags;
                }
            }
        }

        return false;
    }

    private static function coordinate(string $value): string
    {
        [, $author, $identifier] = explode(':', $value, 3);

        return strtolower($author) . ':' . $identifier;
    }
}
