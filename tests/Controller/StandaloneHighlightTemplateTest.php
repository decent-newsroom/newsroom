<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\UserMetadata;
use App\Entity\Article;
use App\Entity\Event;
use App\Entity\User;
use App\Repository\DeletedEventRepository;
use App\Repository\EventRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Nostr\NostrNip19Service;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\Reader\HighlightTags;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Twig\Environment;

final class StandaloneHighlightTemplateTest extends KernelTestCase
{
    public function testTheSharedToolbarKeepsSignedInArticleAndHighlightTargetsDistinct(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $container->set(EventRepository::class, $this->createMock(EventRepository::class));
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $container->get(RequestStack::class)->push($request);
        $viewer = new User();
        $viewer->setNpub('npub1reader');
        $container->get('security.token_storage')->setToken(new UsernamePasswordToken($viewer, 'main', ['ROLE_USER']));

        $pubkey = str_repeat('a', 64);
        $id = str_repeat('b', 64);
        $coordinate = '30023:' . $pubkey . ':article';
        $article = (new Article())->setKind(30023)->setPubkey($pubkey)->setTitle('Article');
        $template = $container->get(Environment::class)->createTemplate('{{ component("Molecules:ArticleSocialActions", props) }}');
        $articleBar = new Crawler($template->render(['props' => ['article' => $article, 'coordinate' => $coordinate]]));
        self::assertSame($coordinate, $articleBar->filter('nav')->attr('data-ui--article-social-actions-coordinate-value'));
        self::assertNull($articleBar->filter('nav')->attr('data-ui--article-social-actions-event-id-value'));
        self::assertSame($coordinate, $articleBar->filter('[data-controller="ui--card-bookmark"]')->attr('data-ui--card-bookmark-coordinate-value'));
        self::assertCount(1, $articleBar->filter('.article-actions-dropdown'));
        self::assertCount(0, $articleBar->filter('[data-action$="#publishRepost"]'));

        $highlightBar = new Crawler($template->render(['props' => ['exactEvent' => (object) [
            'id' => $id, 'kind' => 9802, 'pubkey' => $pubkey,
        ]]]));
        self::assertSame($id, $highlightBar->filter('[data-controller="ui--card-bookmark"]')->attr('data-ui--card-bookmark-event-id-value'));
        self::assertCount(0, $highlightBar->filter('[data-ui--card-bookmark-coordinate-value], .article-actions-dropdown'));
    }

    public function testTheStandaloneQuoteAndSocialControlsUseTheHighlightEvent(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $id = str_repeat('b', 64);
        $source = str_repeat('c', 64);
        $pubkey = str_repeat('a', 64);
        $events = $this->createMock(EventRepository::class);
        $note = new Event();
        $note->setId($source);
        $note->setKind(1);
        $note->setPubkey(str_repeat('d', 64));
        $note->setCreatedAt(1200);
        $note->setContent('The original note.');
        $note->setTags([]);
        $events->expects(self::once())->method('findById')->with($source)->willReturn($note);
        $events->expects(self::never())->method('findCommentsByCoordinate');
        $container->set(EventRepository::class, $events);
        $container->set(DeletedEventRepository::class, $this->createMock(DeletedEventRepository::class));
        $container->set(ContentAuthorAccessPolicy::class, $this->createMock(ContentAuthorAccessPolicy::class));
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->method('getMetadata')->willReturn(new UserMetadata(name: 'Note author'));
        $container->set(RedisCacheService::class, $metadata);
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $container->get(RequestStack::class)->push($request);

        $twig = $container->get(Environment::class);
        $crawler = new Crawler($twig->load('pages/highlight.html.twig')->renderBlock('body', [
            'event' => (object) [
                'id' => $id,
                'pubkey' => $pubkey,
                'content' => 'A <script>quoted passage</script>',
                'created_at' => 1300,
                'kind' => 9802,
            ],
            'author' => new UserMetadata(name: 'Local writer', lud16: ['writer@example.test']),
            'source' => ['event_ref' => $source],
            'refs' => HighlightTags::parse([
                ['context', 'Obsolete context'],
                ['comment', 'Worth reading.'],
                ['r', 'https://example.test/article', 'source'],
                ['L', 'topic'],
                ['l', 'History', 'topic'],
                ['r', 'https://example.test/citation', 'mention'],
            ]),
            'sensitive' => false,
            'interactive' => true,
            'relayHint' => 'wss://relay.example.test',
        ]));

        self::assertSame('A <script>quoted passage</script>', $crawler->filter('blockquote')->text());
        self::assertSame('Worth reading.', $crawler->filter('.highlight-page__comment')->text());
        self::assertStringNotContainsString('Obsolete context', $crawler->text());
        self::assertSame(['https://example.test/article', 'https://example.test/citation'], $crawler->filter('.highlight-annotations a')->extract(['href']));
        self::assertSame('topic · History', $crawler->filter('.highlight-annotations__label')->text());
        self::assertCount(0, $crawler->filter('script'));
        self::assertSame('The original note.', $crawler->filter('.highlight-page__source .event-preview__description')->text());
        self::assertSame('/e/' . (new NostrNip19Service())->encodeNote($source), $crawler->filter('.highlight-page__source .view-full')->attr('href'));
        $toolbar = $crawler->filter('nav.article-social-actions.highlight-page__actions');
        self::assertSame($id, $toolbar->attr('data-ui--article-social-actions-event-id-value'));
        self::assertNull($toolbar->attr('data-ui--article-social-actions-coordinate-value'));
        self::assertSame('9802', $toolbar->attr('data-ui--article-social-actions-article-kind-value'));
        self::assertSame($pubkey, $toolbar->attr('data-ui--article-social-actions-author-pubkey-value'));
        self::assertCount(1, $toolbar->filter('a.article-social-actions__button[href="#highlight-comment-form"]'));
        self::assertSame('/api/reactions/current?eventId=' . $id, $toolbar->attr('data-ui--article-social-actions-reaction-fetch-url-value'));
        self::assertCount(1, $toolbar->filter('[data-action$="#publishRepost"]'));
        self::assertCount(1, $toolbar->filter('a.article-social-actions__button[href="/login"]'));
        self::assertStringContainsString($id, $toolbar->filter('.tip-button-component')->attr('data-live-props-value'));
        $root = json_decode($crawler->filter('#highlight-comment-form form')->attr('data-nostr--nostr-comment-root'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['tag' => 'E', 'value' => $id, 'relay' => 'wss://relay.example.test', 'pubkey' => $pubkey, 'kind' => 9802], $root);
        $discussion = $crawler->filter('turbo-frame#event-discussion[loading="lazy"]');
        self::assertSame('/e/' . (new NostrNip19Service())->encodeNote($id) . '?discussion=1', $discussion->attr('src'));
        self::assertSame($discussion->attr('src') . '#event-discussion', $discussion->selectLink('Read the discussion')->attr('href'));
    }
}
