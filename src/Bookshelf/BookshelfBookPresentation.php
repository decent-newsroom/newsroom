<?php

declare(strict_types=1);

namespace App\Bookshelf;

final class BookshelfBookPresentation
{
    private const PUBLICATION_INDEX_KIND = 30040;
    private const PUBLICATION_CONTENT_KIND = 30041;

    /** @return array<string, mixed>|null */
    public function cardFromEvent(object $event, ?string $relay): ?array
    {
        return $this->mapBook($event, $relay);
    }

    /** @return array<string, mixed>|null */
    public function readerBookFromEvent(object $event): ?array
    {
        return $this->mapBook($event, null, allowEmptyIndex: true);
    }

    /** @return array<string, mixed>|null */
    private function mapBook(object $event, ?string $relay, bool $allowEmptyIndex = false): ?array
    {
        if ((int) ($event->kind ?? 0) !== self::PUBLICATION_INDEX_KIND) {
            return null;
        }

        $tags = $this->normalizeTags($event->tags ?? []);
        $identifier = $this->firstTagValue($tags, 'd', trim: false);
        $id = (string) ($event->id ?? '');
        $pubkey = (string) ($event->pubkey ?? '');
        $chapterCount = $this->chapterCount($tags);
        if ($id === '' || $pubkey === '' || $identifier === null
            || (!$allowEmptyIndex && ($identifier === '' || $chapterCount === 0))) {
            return null;
        }

        return [
            'id' => $id,
            'coordinate' => sprintf('%d:%s:%s', self::PUBLICATION_INDEX_KIND, $pubkey, $identifier),
            'pubkey' => $pubkey,
            'identifier' => $identifier,
            'title' => $this->firstTagValue($tags, 'title') ?? $identifier,
            'summary' => $this->firstNonEmptyTagValue($tags, ['summary', 'description']),
            'authors' => $this->tagValues($tags, 'author'),
            'coverImage' => $this->httpUrlTag($tags, 'image'),
            'source' => $this->httpUrlTag($tags, 'source'),
            'language' => $this->language($tags),
            'releaseDate' => $this->firstNonEmptyTagValue($tags, ['release_date', 'published_on']),
            'version' => $this->firstTagValue($tags, 'version'),
            'type' => $this->firstTagValue($tags, 'type') ?? 'book',
            'topics' => $this->tagValues($tags, 't'),
            'relay' => $relay,
            'createdAt' => (int) ($event->created_at ?? 0),
            'chapterCount' => $chapterCount,
        ];
    }

    private function isChapterCoordinate(string $coordinate): bool
    {
        $parts = explode(':', $coordinate, 3);

        return count($parts) === 3 && (int) $parts[0] === self::PUBLICATION_CONTENT_KIND && $parts[1] !== '' && $parts[2] !== '';
    }

    private function isPublicationCoordinate(string $coordinate): bool
    {
        $parts = explode(':', $coordinate, 3);

        return count($parts) === 3 && (int) $parts[0] === self::PUBLICATION_INDEX_KIND && $parts[1] !== '' && $parts[2] !== '';
    }

    /** @return array<int, array<int, mixed>> */
    private function normalizeTags(mixed $tags): array
    {
        if (!is_array($tags)) {
            return [];
        }

        $normalized = [];
        foreach ($tags as $tag) {
            if ($tag instanceof \stdClass) {
                $tag = (array) $tag;
            }
            if (is_array($tag)) {
                $normalized[] = array_values($tag);
            }
        }

        return $normalized;
    }

    /** @param array<int, array<int, mixed>> $tags */
    private function chapterCount(array $tags): int
    {
        $coordinates = [];
        foreach ($tags as $tag) {
            if (($tag[0] ?? null) === 'a' && is_string($tag[1] ?? null)
                && ($this->isChapterCoordinate($tag[1]) || $this->isPublicationCoordinate($tag[1]))) {
                $coordinates[$tag[1]] = true;
            }
        }

        return count($coordinates);
    }

    /** @param array<int, array<int, mixed>> $tags */
    private function firstTagValue(array $tags, string $name, bool $trim = true): ?string
    {
        foreach ($tags as $tag) {
            if (($tag[0] ?? null) === $name && is_string($tag[1] ?? null)) {
                return $trim ? trim($tag[1]) : $tag[1];
            }
        }

        return null;
    }

    /** @param array<int, array<int, mixed>> $tags */
    private function language(array $tags): ?string
    {
        foreach ($tags as $tag) {
            if (($tag[0] ?? null) !== 'l' || ($tag[2] ?? null) !== 'ISO-639-1'
                || !is_string($tag[1] ?? null)) {
                continue;
            }

            $value = trim($tag[1]);
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /** @param array<int, array<int, mixed>> $tags
     *  @param string[] $names
     */
    private function firstNonEmptyTagValue(array $tags, array $names): ?string
    {
        foreach ($names as $name) {
            $value = $this->firstTagValue($tags, $name);
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /** @param array<int, array<int, mixed>> $tags
     *  @return string[]
     */
    private function tagValues(array $tags, string $name): array
    {
        $values = [];
        foreach ($tags as $tag) {
            if (($tag[0] ?? null) !== $name || !is_string($tag[1] ?? null)) {
                continue;
            }
            $value = trim($tag[1]);
            if ($value !== '' && !in_array($value, $values, true)) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /** @param array<int, array<int, mixed>> $tags */
    private function httpUrlTag(array $tags, string $name): ?string
    {
        $url = $this->firstTagValue($tags, $name);
        if ($url === null || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true) || (string) parse_url($url, PHP_URL_HOST) === '') {
            return null;
        }

        return $url;
    }
}
