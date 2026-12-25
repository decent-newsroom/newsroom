<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

final class OpenGraphTemplateTest extends KernelTestCase
{
    /** @dataProvider articleImages */
    public function testArticleUsesItsCoverOrTheSiteFallback(?string $image, string $expected): void
    {
        $head = $this->renderHead('pages/article.html.twig', [
            'article' => ['title' => 'An article', 'summary' => 'Summary', 'image' => $image],
            'author' => null,
            'npub' => 'npub1kg4sdvz3l4fr99n2jdz2vdxe2mpacva87hkdetv76ywacsfq5leqquw5te',
            'canonical' => 'https://example.test/article',
        ]);

        $this->assertOpenGraph($head, $expected);
    }

    public static function articleImages(): iterable
    {
        yield 'cover' => ['https://example.test/cover.png', 'https://example.test/cover.png'];
        yield 'fallback' => [null, 'dn-logo'];
    }

    /** @dataProvider eventImages */
    public function testEventUsesSelectedImageForBothOpenGraphAndTwitter(array $event, ?array $author, string $expected): void
    {
        $head = $this->renderHead('event/index.html.twig', ['event' => $event, 'author' => $author]);
        $this->assertOpenGraph($head, $expected);
        $crawler = new Crawler($head);
        self::assertSame($crawler->filter('meta[property="og:image"]')->attr('content'), $crawler->filter('meta[name="twitter:image"]')->attr('content'));
    }

    public static function eventImages(): iterable
    {
        yield 'picture' => [['kind' => 20, 'tags' => [['url', 'https://example.test/picture.png']]], ['picture' => 'https://example.test/author.png'], 'https://example.test/picture.png'];
        yield 'video thumbnail' => [['kind' => 21, 'tags' => [['thumb', 'https://example.test/video.png']]], null, 'https://example.test/video.png'];
        yield 'author' => [['kind' => 1, 'tags' => []], ['picture' => 'https://example.test/author.png'], 'https://example.test/author.png'];
        yield 'fallback' => [['kind' => 1, 'tags' => []], null, 'apple-touch-icon'];
    }

    private function renderHead(string $template, array $context): string
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(RequestStack::class)->push(Request::create('http://localhost/article'));
        $twig = $container->get(Environment::class);
        $wrapper = "{% extends '" . $template . "' %}{% block layout %}{% endblock %}{% block header %}{% endblock %}{% block javascripts %}{% endblock %}{% block stylesheets %}{% endblock %}{% block page_stylesheets %}{% endblock %}";

        return $twig->createTemplate($wrapper)->render($context);
    }

    private function assertOpenGraph(string $head, string $image): void
    {
        $crawler = new Crawler($head);
        $images = $crawler->filter('meta[property="og:image"]');
        self::assertCount(1, $images);
        if (in_array($image, ['dn-logo', 'apple-touch-icon'], true)) {
            self::assertMatchesRegularExpression('~^http://localhost/assets/(?:images|icons)/' . $image . '(?:-[^/]+)?\\.png$~', $images->attr('content'));
        } else {
            self::assertSame($image, $images->attr('content'));
        }
        $siteNames = $crawler->filter('meta[property="og:site_name"]');
        self::assertCount(1, $siteNames);
        self::assertSame('Decent Newsroom', $siteNames->attr('content'));
    }
}
