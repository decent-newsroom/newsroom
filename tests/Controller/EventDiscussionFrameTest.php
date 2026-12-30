<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\UserMetadata;
use App\Entity\Event;
use App\Repository\EventRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Nostr\NostrNip19Service;
use App\Service\Reader\ContentAuthorAccessPolicy;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EventDiscussionFrameTest extends WebTestCase
{
    public function testAnonymousFrameRendersLocalReplyToTheOriginalAddressableEvent(): void
    {
        $client = static::createClient();
        $root = new Event();
        $root->setId(str_repeat('a', 64));
        $root->setPubkey(str_repeat('b', 64));
        $root->setKind(30030);
        $root->setTags([['d', 'my:set']]);
        $coordinate = '30030:' . $root->getPubkey() . ':my:set';
        $comment = new Event();
        $comment->setId(str_repeat('c', 64));
        $comment->setPubkey(str_repeat('d', 64));
        $comment->setKind(1111);
        $comment->setTags([['A', $coordinate]]);
        $comment->setContent('A locally stored reply to the set.');

        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findById')->with($root->getId())->willReturn($root);
        $events->expects(self::once())->method('findCommentsByCoordinate')->with($coordinate, null, 500, 5000)->willReturn([$comment]);
        static::getContainer()->set(EventRepository::class, $events);
        $access = $this->createMock(ContentAuthorAccessPolicy::class);
        $access->expects(self::once())->method('assertReadable')->with($root->getPubkey());
        static::getContainer()->set(ContentAuthorAccessPolicy::class, $access);
        $profiles = $this->getMockBuilder(RedisCacheService::class)
            ->disableOriginalConstructor()->onlyMethods(['getMultipleMetadata'])->getMock();
        $profiles->method('getMultipleMetadata')->willReturn([$comment->getPubkey() => new UserMetadata(name: 'Local reader')]);
        static::getContainer()->set(RedisCacheService::class, $profiles);

        $url = '/e/' . (new NostrNip19Service())->encodeNote($root->getId()) . '?discussion=1';
        $crawler = $client->request('GET', $url, server: ['HTTP_TURBO_FRAME' => 'event-discussion']);

        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSelectorNotExists('turbo-frame[src], .comment-form-toggle, .site-header');
        self::assertSelectorTextContains('turbo-frame#event-discussion .comment .card-body', $comment->getContent());
        $form = $crawler->filter('#event-discussion .comment-reply-toggle form');
        $rootContext = json_decode($form->attr('data-nostr--nostr-comment-root'), true, flags: JSON_THROW_ON_ERROR);
        $parentContext = json_decode($form->attr('data-nostr--nostr-comment-parent'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['tag' => 'A', 'value' => $coordinate, 'relay' => null, 'pubkey' => $root->getPubkey(), 'kind' => 30030], $rootContext);
        self::assertSame(['tag' => 'e', 'value' => $comment->getId(), 'relay' => null, 'pubkey' => $comment->getPubkey(), 'kind' => 1111], $parentContext);
    }
}
