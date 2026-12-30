<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\UserMetadata;
use App\Repository\EventRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Nostr\NostrNip19Service;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;

final class MediaPostToolbarTemplateTest extends KernelTestCase
{
    /** @dataProvider posts */
    public function testTheStandaloneMediaViewerAndDiscussionShareTheRenderedTarget(int $kind, ?string $dTag, bool $interactive): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $id = str_repeat('b', 64);
        $author = str_repeat('a', 64);
        $profile = new UserMetadata(name: 'Local author', lud16: ['author@example.test']);
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->method('getMetadata')->willReturn($profile);
        $container->set(RedisCacheService::class, $metadata);
        $container->set(EventRepository::class, $this->createMock(EventRepository::class));
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $container->get(RequestStack::class)->push($request);
        $mediaUrl = $kind === 20 ? 'https://media.test/post.jpg' : 'https://media.test/post.mp4';
        $tags = [['imeta', 'url ' . $mediaUrl, 'm ' . ($kind === 20 ? 'image/jpeg' : 'video/mp4')], ['t', 'photography']];
        if ($dTag !== null) {
            $tags[] = ['d', $dTag];
        }
        if (!$interactive) {
            $tags[] = ['content-warning', 'warning'];
        }
        $coordinate = $kind >= 30000 ? $kind . ':' . $author . ':' . ($dTag ?? '') : null;
        $event = (object) ['id' => $id, 'pubkey' => $author, 'kind' => $kind, 'created_at' => 1300, 'tags' => $tags, 'content' => ''];
        $crawler = new Crawler($container->get(Environment::class)->load('event/index.html.twig')->renderBlock('body', [
            'event' => $event, 'author' => $profile, 'interactiveMedia' => $interactive,
            'isMedia' => true, 'mediaCoordinate' => $coordinate, 'relayHint' => 'wss://relay.example.test',
        ]));

        self::assertCount(1, $crawler->filter($kind === 20 ? '.picture-event img' : '.video-event video[controls] source'));
        self::assertCount(0, $crawler->filter('.event-meta-block'));
        self::assertCount(1, $crawler->filter('turbo-frame#event-discussion[loading="lazy"]'));
        $form = $crawler->filter($interactive ? '#media-comment-composer[hidden] form' : 'details.comment-form-toggle form');
        $root = json_decode($form->attr('data-nostr--nostr-comment-root'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($coordinate === null ? 'E' : 'A', $root['tag']);
        self::assertSame($coordinate ?? $id, $root['value']);
        $toolbar = $crawler->filter('nav.article-social-actions');
        self::assertCount($interactive ? 1 : 0, $toolbar);
        if ($interactive) {
            self::assertSame($id, $toolbar->attr('data-ui--article-social-actions-event-id-value'));
            self::assertSame((string) $kind, $toolbar->attr('data-ui--article-social-actions-article-kind-value'));
            self::assertSame($coordinate, $toolbar->attr('data-ui--article-social-actions-coordinate-value'));
            self::assertStringEndsWith('/api/reactions/current?eventId=' . $id, $toolbar->attr('data-ui--article-social-actions-reaction-fetch-url-value'));
            self::assertStringEndsWith('/e/' . (new NostrNip19Service())->encodeNote($id), $toolbar->attr('data-ui--article-social-actions-canonical-url-value'));
            self::assertCount(1, $toolbar->filter('[aria-controls="media-comment-composer"]'));
            self::assertCount(0, $crawler->filter('details.comment-form-toggle'));
            self::assertStringContainsString($id, $toolbar->filter('.tip-button-component')->attr('data-live-props-value'));
        }
    }

    public static function posts(): iterable
    {
        yield 'one picture gallery' => [20, null, true];
        yield 'regular video' => [21, null, true];
        yield 'named addressable video' => [34235, 'film', true];
        yield 'implicit empty addressable video identifier' => [34236, null, true];
        yield 'warning retains existing discussion' => [22, null, false];
    }
}
