<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use App\Twig\Components\Molecules\CardPlaceholder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;

final class CardPlaceholderTest extends TestCase
{
    /** @dataProvider references */
    public function testMissingReferencesRenderAsLocalStateWithoutFetchControls(object $item, string $identity): void
    {
        $component = new CardPlaceholder();
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'), ['autoescape' => 'html']);
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));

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
    }

    public static function references(): iterable
    {
        yield 'coordinate with colon' => [(object) ['coordinate' => '30023:' . str_repeat('a', 64) . ':a:b'], ':a:b'];
        yield 'id and relay hint' => [(object) ['id' => str_repeat('b', 64), 'relayHint' => 'wss://hint.example'], 'bbbbbbbbbbbb...bbbbbbbb'];
        yield 'coordinate parts' => [(object) ['kind' => 30023, 'pubkey' => str_repeat('a', 64), 'slug' => 'a:b'], ':a:b'];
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
