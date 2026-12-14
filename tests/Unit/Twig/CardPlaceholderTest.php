<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use App\Service\Nostr\NostrNip19Service;
use App\Twig\Components\Molecules\CardPlaceholder;
use App\Twig\Filters;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class CardPlaceholderTest extends TestCase
{
    /** @dataProvider references */
    public function testMissingReferencesLinkToFetchWithoutAController(object $item, string $identity, ?array $reference): void
    {
        $component = new CardPlaceholder();
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'), ['autoescape' => 'html']);
        $twig->addExtension(new Filters());
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));
        $twig->addFunction(new TwigFunction('path', static fn (string $route, array $parameters): string => '/e/' . $parameters['nevent']));

        $html = $twig->render('components/Molecules/CardPlaceholder.html.twig', [
            'item' => $item,
            'heading' => $component->heading,
            'description' => $component->description,
            'variant' => $component->variant,
        ]);

        self::assertStringContainsString('local_content.not_available', $html);
        self::assertStringContainsString('bookshelf.reader_unavailable', $html);
        self::assertStringContainsString($identity, $html);
        self::assertStringNotContainsString('<button', $html);
        self::assertStringNotContainsString('data-controller', $html);
        self::assertStringNotContainsString('data-article-relays', $html);
        if ($reference === null) {
            self::assertStringNotContainsString('href=', $html);
        } else {
            self::assertSame(1, preg_match('~href="/e/([a-z0-9]+)"~', $html, $link));
            self::assertSame($reference, (new NostrNip19Service())->decode($link[1]));
            self::assertStringContainsString('event_fetch.action', $html);
        }
    }

    public static function references(): iterable
    {
        $pubkey = str_repeat('a', 64);
        $eventId = str_repeat('b', 64);
        $relays = ['wss://hint.example', 'wss://other.example'];
        yield 'coordinate with colon and relay hints' => [
            (object) ['coordinate' => '30023:' . $pubkey . ':a:b', 'relayHints' => $relays],
            ':a:b',
            ['pubkey' => $pubkey, 'identifier' => 'a:b', 'kind' => 30023, 'relays' => $relays],
        ];
        yield 'id and relay hint' => [
            (object) ['id' => $eventId, 'relayHint' => $relays[0]],
            'bbbbbbbbbbbb...bbbbbbbb',
            ['event_id' => $eventId, 'relays' => [$relays[0]]],
        ];
        yield 'draft coordinate' => [(object) ['coordinate' => '30024:' . $pubkey . ':a:b'], ':a:b', null];
        yield 'unresolved coordinate' => [(object) ['coordinate' => '30023:invalid:a:b'], ':a:b', null];
        yield 'coordinate parts' => [(object) ['kind' => 30023, 'pubkey' => $pubkey, 'slug' => 'a:b'], ':a:b', null];
    }

    public function testLocalStatusKeysExistInEveryLocale(): void
    {
        foreach (['en', 'de', 'es', 'fr', 'it', 'sl'] as $locale) {
            $translations = Yaml::parseFile(dirname(__DIR__, 3) . '/translations/messages.' . $locale . '.yaml');
            self::assertNotEmpty($translations['local_content']['not_available'] ?? null, $locale);
            self::assertNotEmpty($translations['bookshelf']['reader_unavailable'] ?? null, $locale);
        }
    }
}
