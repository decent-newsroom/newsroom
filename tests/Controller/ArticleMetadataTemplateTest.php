<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

final class ArticleMetadataTemplateTest extends KernelTestCase
{
    public function testArticleTitleAndDescriptionAreEscapedAndTruncated(): void
    {
        self::bootKernel();
        $template = static::getContainer()->get(Environment::class)->load('pages/article.html.twig');
        $article = ['title' => 'A "quoted" title', 'summary' => '<b>News & views</b>'];

        self::assertSame('A &quot;quoted&quot; title | Decent Newsroom', $template->renderBlock('title', ['article' => $article]));
        self::assertSame('News &amp; views', $template->renderBlock('description', ['article' => $article]));
        self::assertSame(str_repeat('a', 158) . '…', $template->renderBlock('description', ['article' => ['summary' => str_repeat('a', 200)]]));
    }

    public function testEmptySummaryUsesDefaultDescription(): void
    {
        self::bootKernel();
        $twig = static::getContainer()->get(Environment::class);
        $default = $twig->load('base.html.twig')->renderBlock('description');
        $article = $twig->load('pages/article.html.twig');

        foreach ([null, '', ' <b> </b> '] as $summary) {
            self::assertSame($default, $article->renderBlock('description', ['article' => ['summary' => $summary]]));
        }
    }

    public function testCanonicalLinkUsesArticleCanonicalAndIsOmittedForDrafts(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $container->get(RequestStack::class)->push(Request::create('http://localhost/article'));
        $template = $container->get(Environment::class)->createTemplate("{% extends 'pages/article.html.twig' %}{% block layout %}{% endblock %}{% block header %}{% endblock %}{% block javascripts %}{% endblock %}{% block stylesheets %}{% endblock %}{% block page_stylesheets %}{% endblock %}");
        $context = [
            'article' => ['title' => 'Article', 'summary' => '', 'image' => null],
            'author' => null,
            'npub' => 'npub1kg4sdvz3l4fr99n2jdz2vdxe2mpacva87hkdetv76ywacsfq5leqquw5te',
            'canonical' => 'https://example.test/author/d/article',
        ];
        $crawler = new Crawler($template->render($context));
        self::assertSame($context['canonical'], $crawler->filter('link[rel="canonical"]')->attr('href'));
        self::assertSame($context['canonical'], $crawler->filter('meta[property="og:url"]')->attr('content'));

        $draft = new Crawler($template->render($context + ['isDraft' => true]));
        self::assertCount(0, $draft->filter('link[rel="canonical"]'));
    }
}
