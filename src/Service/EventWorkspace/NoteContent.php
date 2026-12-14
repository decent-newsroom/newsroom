<?php

declare(strict_types=1);

namespace App\Service\EventWorkspace;

use App\Entity\Event;
use App\Util\ImetaParser;
use nostriphant\NIP19\Bech32;

final class NoteContent
{
    public static function fromAuthorizedEvent(Event $event): array
    {
        $tags = $event->getTags();
        $content = $event->getContent();
        $title = self::firstText($tags, 'title');
        if (trim($content) === '') {
            $content = self::firstText($tags, 'alt', 'summary') ?? '';
        }
        $blocks = self::blocks($content, $tags);

        return [
            'pubkey' => $event->getPubkey(),
            'title' => $title,
            'blocks' => $blocks,
            'identifier' => $title === null && $blocks === [] ? (string) Bech32::note($event->getId()) : null,
        ];
    }

    private static function firstText(array $tags, string ...$names): ?string
    {
        foreach ($tags as $tag) {
            if (in_array($tag[0] ?? null, $names, true) && is_string($tag[1] ?? null) && trim($tag[1]) !== '') {
                return $tag[1];
            }
        }
        return null;
    }

    /**
     * Place each signed image attachment at its first mention in the note.
     * Unmentioned attachments follow the text in tag order.
     *
     * @return list<array{text: string}|array{imageTags: array}>
     */
    private static function blocks(string $content, array $tags): array
    {
        $images = self::images($tags);
        $blocks = [];
        $remaining = $images;
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $offset = 0;
        preg_match_all('~https?://[^\s<>"\']+~iu', $content, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$token, $position]) {
            $url = isset($images[$token]) ? $token : rtrim($token, '.,!?;:)]}');
            if (!isset($images[$url])) {
                continue;
            }
            self::appendParagraphs($blocks, substr($content, $offset, $position - $offset));
            if (isset($remaining[$url])) {
                $blocks[] = ['imageTags' => $remaining[$url]];
                unset($remaining[$url]);
            }
            $offset = $position + strlen($url);
        }
        self::appendParagraphs($blocks, substr($content, $offset));
        foreach ($remaining as $imageTags) {
            $blocks[] = ['imageTags' => $imageTags];
        }

        return $blocks;
    }

    private static function images(array $tags): array
    {
        $images = [];
        $alt = self::firstText($tags, 'alt');
        foreach (ImetaParser::parseAll($tags) as $metadata) {
            $url = ImetaParser::getString($metadata, 'url');
            if (!self::isMediaUrl($url) || isset($images[$url])) {
                continue;
            }
            $mime = ImetaParser::getString($metadata, 'm');
            $isImage = $mime === null || $mime === ''
                ? preg_match('/\.(?:avif|gif|jpe?g|png|svg|webp)$/iD', (string) parse_url($url, PHP_URL_PATH))
                : str_starts_with(strtolower($mime), 'image/');
            if (!$isImage) {
                continue;
            }
            $imageTag = ['imeta', 'url ' . $url];
            foreach (['alt', 'dim', 'blurhash'] as $field) {
                $value = ImetaParser::getString($metadata, $field);
                if ($value !== null) {
                    $imageTag[] = $field . ' ' . $value;
                }
            }
            foreach (ImetaParser::getArray($metadata, 'fallback') as $fallback) {
                if (self::isMediaUrl($fallback)) {
                    $imageTag[] = 'fallback ' . $fallback;
                }
            }
            $images[$url] = $alt === null ? [$imageTag] : [$imageTag, ['alt', $alt]];
        }

        return $images;
    }

    private static function isMediaUrl(?string $url): bool
    {
        if ($url === null || str_contains($url, '\\') || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && !isset($parts['user']) && !isset($parts['pass']);
    }

    private static function appendParagraphs(array &$blocks, string $text): void
    {
        foreach (preg_split('/\n[\t ]*\n/', trim($text), flags: PREG_SPLIT_NO_EMPTY) as $paragraph) {
            $blocks[] = ['text' => $paragraph];
        }
    }
}
