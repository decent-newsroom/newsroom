<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use App\Twig\Components\Atoms\LatestEssayistArticles;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;

final class LatestEssayistArticlesUnavailableTest extends TestCase
{
    public function testComponentHasNoDataLoaderOrSuccessShapedEmptyResult(): void
    {
        $component = new LatestEssayistArticles();
        $component->limit = 2;
        self::assertNull((new \ReflectionClass($component))->getConstructor());
        self::assertFalse(method_exists($component, 'mount'));
        self::assertFalse(property_exists($component, 'articles'));
    }

    public function testSidebarAlwaysRendersExplicitUnavailableNotice(): void
    {
        $twig = new Environment(new FilesystemLoader(__DIR__ . '/../../../templates'), [
            'strict_variables' => true,
        ]);
        $twig->addFilter(new TwigFilter('trans', static function (string $key): string {
            self::assertSame('essayist.feed.unavailable', $key);
            return 'Essayist feeds are unavailable.';
        }));
        $html = $twig->render('components/Atoms/LatestEssayistArticles.html.twig');
        self::assertStringContainsString('role="status"', $html);
        self::assertStringContainsString('Essayist feeds are unavailable.', $html);
        self::assertStringNotContainsString('<a ', $html);
    }

    public function testUnusedFeedServiceAndConfigurationAreRemoved(): void
    {
        self::assertFalse(class_exists('App\\Service\\Essayist\\EssayistFeedService'));
        $config = Yaml::parseFile(__DIR__ . '/../../../config/services.yaml');
        self::assertArrayNotHasKey('App\\Service\\Essayist\\EssayistFeedService', $config['services']);
    }
}
