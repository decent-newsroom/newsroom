<?php

declare(strict_types=1);

namespace App\Service\Reader;

use App\Dto\EventWorkspace\EventPresentation;
use App\Entity\Highlight;

/** Display data from a kind 9802 event. Source access is checked separately. */
final class HighlightTags
{
    public static function fromHighlight(Highlight $highlight): array
    {
        $tags = $highlight->getRawEvent()['tags'] ?? [];

        return self::parse(is_array($tags) ? $tags : [], $highlight->getArticleCoordinate());
    }

    /**
     * @return array{
     *     event_ref: ?string, article_coordinate: ?string, relay_hints: list<string>,
     *     comment: ?string, warning: ?string, sensitive: bool,
     *     annotations: list<array{type: string, value: string, namespace?: string, isLink?: bool}>
     * }
     */
    public static function parse(array $tags, ?string $storedCoordinate = null): array
    {
        $eventId = $comment = $warning = null;
        $addresses = $annotations = [];
        foreach ($tags as $tag) {
            if (!is_array($tag) || !is_string($tag[0] ?? null) || !is_string($tag[1] ?? null) || trim($tag[1]) === '') {
                continue;
            }
            $value = $tag[1];
            $marker = is_string($tag[2] ?? null) ? $tag[2] : '';
            switch ($tag[0]) {
                case 'e':
                    if (preg_match('/^[0-9a-f]{64}$/iD', $value)) {
                        $eventId ??= strtolower($value);
                    }
                    break;
                case 'a':
                case 'A':
                    if (preg_match('/^3[0-9]{4}:[0-9a-f]{64}:/i', $value)) {
                        $addresses[$value] ??= [];
                        if (preg_match('#^wss?://#i', $marker) && !in_array($marker, $addresses[$value], true)) {
                            $addresses[$value][] = $marker;
                        }
                    }
                    break;
                case 'r':
                    $annotations[] = [
                        'type' => $marker === 'mention' ? 'mention' : 'source',
                        'value' => $value,
                        'isLink' => preg_match('#^https?://#i', $value) === 1 && filter_var($value, FILTER_VALIDATE_URL) !== false,
                    ];
                    break;
                case 'l':
                case 'label':
                    $annotations[] = ['type' => 'label', 'value' => $value, 'namespace' => $marker];
                    break;
                case 't':
                    $annotations[] = ['type' => 'topic', 'value' => $value];
                    break;
                case 'comment':
                    $comment ??= $value;
                    break;
                case 'content-warning':
                    $warning ??= $value;
                    break;
            }
        }

        $coordinate = $storedCoordinate !== null && isset($addresses[$storedCoordinate])
            ? $storedCoordinate
            : (array_key_first($addresses) ?? $storedCoordinate);

        return [
            'event_ref' => $eventId,
            'article_coordinate' => $coordinate,
            'relay_hints' => $coordinate !== null ? ($addresses[$coordinate] ?? []) : [],
            'comment' => $comment,
            'warning' => $warning,
            'sensitive' => EventPresentation::hasSensitiveTagEvidence($tags),
            'annotations' => $annotations,
        ];
    }
}
