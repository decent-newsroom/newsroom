<?php

declare(strict_types=1);

namespace App\Tests\Unit\Unfold;

use DecentNewsroom\UnfoldBundle\Content\PostData;
use DecentNewsroom\UnfoldBundle\Contract\Comment;
use DecentNewsroom\UnfoldBundle\Contract\CommentProviderInterface;
use DecentNewsroom\UnfoldBundle\Contract\InteractionDelivery;
use DecentNewsroom\UnfoldBundle\Contract\InteractionPage;
use DecentNewsroom\UnfoldBundle\Contract\InteractionReaderInterface;
use DecentNewsroom\UnfoldBundle\Contract\InteractionState;
use DecentNewsroom\UnfoldBundle\Contract\InteractionTarget;
use DecentNewsroom\UnfoldBundle\Contract\MarkdownConverterInterface;
use DecentNewsroom\UnfoldBundle\Contract\NostrEvent;
use DecentNewsroom\UnfoldBundle\Contract\ProfileMetadataProviderInterface;
use DecentNewsroom\UnfoldBundle\Contract\PublicationSite;
use DecentNewsroom\UnfoldBundle\Contract\ReaderIdentityInterface;
use DecentNewsroom\UnfoldBundle\Contract\ReaderWriteLimiterInterface;
use DecentNewsroom\UnfoldBundle\Contract\SignedInteractionPublisherInterface;
use DecentNewsroom\UnfoldBundle\Controller\ReaderInteractionController;
use DecentNewsroom\UnfoldBundle\Interactions\InteractionPolicy;
use DecentNewsroom\UnfoldBundle\Interactions\InteractionView;
use DecentNewsroom\UnfoldBundle\Theme\ContextBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

final class ReaderInteractionControllerTest extends TestCase
{
    private InteractionTarget $target;
    private InteractionReaderInterface $reader;
    private SignedInteractionPublisherInterface $publisher;
    private ?string $pubkey;
    private ReaderInteractionController $controller;
    private bool $failReads = false;
    private bool $targetAvailable = true;
    private InteractionPage $page;
    private InteractionState $state;

    protected function setUp(): void
    {
        $this->pubkey = str_repeat('c', 64);
        $event = new NostrEvent(str_repeat('b', 64), str_repeat('a', 64), 30817, 'Content', [['d', 'Spec:with/slash ']], time(), str_repeat('f', 128));
        $this->target = new InteractionTarget('30040:' . str_repeat('a', 64) . ':root', PostData::fromEvent($event), $event, 'wss://relay.example');
        $this->reader = $this->createMock(InteractionReaderInterface::class);
        $this->reader->expects(self::never())->method('refresh');
        $this->reader->method('target')->willReturnCallback(fn(): ?InteractionTarget => $this->targetAvailable ? $this->target : null);
        $this->state = new InteractionState(false, false, 0, 0);
        $this->page = new InteractionPage([], null, 0);
        $this->reader->method('state')->willReturnCallback(fn(): InteractionState => $this->state);
        $this->reader->method('thread')->willReturnCallback(function (): InteractionPage {
            if ($this->failReads) {
                throw new \RuntimeException('Local discussion unavailable');
            }
            return $this->page;
        });
        $this->publisher = $this->createMock(SignedInteractionPublisherInterface::class);
        $identity = $this->createMock(ReaderIdentityInterface::class);
        $identity->method('pubkey')->willReturnCallback(fn(): ?string => $this->pubkey);
        $identity->method('loginUrl')->willReturn('https://publication.localhost/login');
        $limiter = $this->createMock(ReaderWriteLimiterInterface::class);
        $limiter->method('consume')->willReturn(true);
        $csrf = $this->createMock(CsrfTokenManagerInterface::class);
        $csrf->method('getToken')->willReturn(new CsrfToken('reader', 'valid'));
        $csrf->method('isTokenValid')->willReturnCallback(static fn(CsrfToken $token): bool => $token->getValue() === 'valid');
        $profiles = $this->createMock(ProfileMetadataProviderInterface::class);
        $profiles->method('getMultipleMetadata')->willReturn([]);
        $context = new ContextBuilder($this->createMock(MarkdownConverterInterface::class), new ArrayAdapter(), $profiles, $this->createMock(CommentProviderInterface::class));
        $translator = new Translator('en');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', dirname(__DIR__, 3) . '/translations/messages.en.yaml', 'en');
        $this->controller = new ReaderInteractionController($this->reader, $this->publisher, $identity, $limiter, new InteractionPolicy(), new InteractionView($profiles, $context), $csrf, $translator, new NullLogger());
    }

    public function testAnonymousPublicReadHasNoOwnStateOrRefresh(): void
    {
        $this->pubkey = null;
        $response = $this->controller->index($this->request());
        self::assertSame(200, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        self::assertSame([], $data['comments']);
        self::assertSame('local', $data['refresh_status']);
        self::assertArrayNotHasKey('pubkey', $data);
        self::assertArrayNotHasKey('csrf_token', $data);
    }

    public function testOwnStateIsNeverCacheable(): void
    {
        $response = $this->controller->me($this->request());
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertSame($this->pubkey, json_decode($response->getContent(), true)['pubkey']);
    }

    public function testAnonymousWriteIsRejectedBeforePublisher(): void
    {
        $this->pubkey = null;
        $this->publisher->expects(self::never())->method('publish');
        self::assertSame(401, $this->controller->prepare($this->request('POST', ['action' => 'comment', 'content' => 'Hello']))->getStatusCode());
    }

    public function testBadCsrfAndForeignOriginAreRejected(): void
    {
        self::assertSame(403, $this->controller->prepare($this->request('POST', ['action' => 'like', '_token' => 'bad']))->getStatusCode());
        $request = $this->request('POST', ['action' => 'like']);
        $request->headers->set('Origin', 'https://foreign.example');
        self::assertSame(403, $this->controller->prepare($request)->getStatusCode());
    }

    public function testLocalAcceptanceIsQueuedNotPublished(): void
    {
        $event = (new InteractionPolicy())->prepare($this->target, $this->pubkey, 'like');
        $event = [...$event, 'id' => str_repeat('d', 64), 'sig' => str_repeat('e', 128)];
        $this->publisher->expects(self::once())->method('publish')->with($event, $this->target, $this->pubkey)
            ->willReturn(new InteractionDelivery($event['id'], 'queued', true));
        $response = $this->controller->publish($this->request('POST', ['action' => 'like', 'event' => $event]));
        self::assertSame(200, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        self::assertTrue($data['local_commit']);
        self::assertFalse($data['published']);
        self::assertSame('queued', $data['status']);
    }

    public function testAlteredSignedTargetNeverReachesPublisher(): void
    {
        $event = (new InteractionPolicy())->prepare($this->target, $this->pubkey, 'like');
        $event['tags'][0][1] = str_repeat('0', 64);
        $event = [...$event, 'id' => str_repeat('d', 64), 'sig' => str_repeat('e', 128)];
        $this->publisher->expects(self::never())->method('publish');
        self::assertSame(409, $this->controller->publish($this->request('POST', ['action' => 'like', 'event' => $event]))->getStatusCode());
    }

    public function testForeignParentCannotBeRepliedTo(): void
    {
        $this->reader->method('parent')->willReturn(null);
        $this->publisher->expects(self::never())->method('publish');
        self::assertSame(422, $this->controller->prepare($this->request('POST', ['action' => 'reply', 'parent_id' => str_repeat('d', 64), 'content' => 'Hello']))->getStatusCode());
    }

    /** @dataProvider commentActions */
    public function testPrepareAcceptsExactly4000Utf8Bytes(string $action): void
    {
        $this->reader->method('parent')->willReturn(new Comment(str_repeat('d', 64), 1111, str_repeat('e', 64), 'Parent', time()));
        $content = str_repeat("\xC3\xA9", 2000);
        $response = $this->controller->prepare($this->request('POST', ['action' => $action, 'parent_id' => str_repeat('d', 64), 'content' => $content]));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame($content, json_decode($response->getContent(), true)['event']['content']);
    }

    /** @dataProvider invalidComments */
    public function testPrepareAndPublishDistinguishCommentErrors(string $action, string $content, string $key, string $message): void
    {
        $parent = new Comment(str_repeat('d', 64), 1111, str_repeat('e', 64), 'Parent', time());
        $this->reader->method('parent')->willReturn($parent);
        $this->publisher->expects(self::never())->method('publish');
        $data = ['action' => $action, 'parent_id' => $parent->id, 'content' => $content];
        $prepared = (new InteractionPolicy())->prepare($this->target, $this->pubkey, $action, 'Valid', $parent);
        $event = [...$prepared, 'content' => $content, 'id' => str_repeat('d', 64), 'sig' => str_repeat('e', 128)];

        foreach ([
            $this->controller->prepare($this->request('POST', $data)),
            $this->controller->publish($this->request('POST', [...$data, 'event' => $event])),
        ] as $response) {
            self::assertSame(422, $response->getStatusCode());
            self::assertSame(['error' => $message, 'error_key' => $key], json_decode($response->getContent(), true));
        }
    }

    public function testNonStringCommentStillCannotBePrepared(): void
    {
        $response = $this->controller->prepare($this->request('POST', ['action' => 'comment', 'content' => ['Invalid']]));
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('unfold_interactions.invalid', json_decode($response->getContent(), true)['error_key']);
    }

    public static function invalidComments(): iterable
    {
        foreach (['comment', 'reply'] as $action) {
            yield $action . ' empty' => [$action, '', 'unfold_interactions.invalid_comment', 'Write something before posting.'];
            yield $action . ' whitespace' => [$action, " \t\n\r", 'unfold_interactions.invalid_comment', 'Write something before posting.'];
            yield $action . ' 4001 UTF-8 bytes' => [$action, str_repeat("\xC3\xA9", 2000) . 'a', 'unfold_interactions.comment_too_long', 'This comment is a little too long. Please shorten it before posting.'];
        }
    }

    public static function commentActions(): iterable
    {
        yield 'comment' => ['comment'];
        yield 'reply' => ['reply'];
    }

    public function testUnavailableReadIsNotSuccessfulEmptyDiscussion(): void
    {
        $this->failReads = true;
        self::assertSame(503, $this->controller->index($this->request())->getStatusCode());
    }

    public function testReadPreservesLocalDiscussionCountsAndCursorWithoutRefresh(): void
    {
        $comment = new Comment(str_repeat('d', 64), 1111, str_repeat('e', 64), 'Local comment', 123);
        $this->page = new InteractionPage([$comment], 'next-page', 7);
        $this->state = new InteractionState(true, true, 3, 2);
        $this->reader->expects(self::once())->method('thread')->with($this->target, 'previous-page')->willReturn($this->page);
        $request = $this->request();
        $request->query->set('cursor', 'previous-page');
        $response = $this->controller->index($request);
        self::assertSame(200, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        self::assertSame($comment->id, $data['comments'][0]['id']);
        self::assertSame(7, $data['comments_count']);
        self::assertSame('next-page', $data['next_cursor']);
        self::assertSame(3, $data['likes']);
        self::assertSame(2, $data['reposts']);
        self::assertSame('local', $data['refresh_status']);
    }

    public function testUnavailableTargetIsNotFetchedAndDoesNotExposeLocalState(): void
    {
        $this->targetAvailable = false;
        $this->reader->expects(self::never())->method('thread');
        $this->reader->expects(self::never())->method('state');
        self::assertSame(404, $this->controller->index($this->request())->getStatusCode());
        self::assertSame(404, $this->controller->me($this->request())->getStatusCode());
    }

    public function testStatusReadDoesNotRetryOrRepublishStoredEvent(): void
    {
        $eventId = str_repeat('d', 64);
        $this->publisher->expects(self::once())->method('status')
            ->with($eventId, $this->target, $this->pubkey)
            ->willReturn(new InteractionDelivery($eventId, 'queued', true));
        $this->publisher->expects(self::never())->method('retry');
        $this->publisher->expects(self::never())->method('publish');
        $response = $this->controller->status($this->request('GET', ['event_id' => $eventId]));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('queued', json_decode($response->getContent(), true)['status']);
    }

    public function testExplicitRetryStillRequestsRelayDelivery(): void
    {
        $eventId = str_repeat('d', 64);
        $this->publisher->expects(self::once())->method('retry')
            ->with($eventId, $this->target, $this->pubkey)
            ->willReturn(new InteractionDelivery($eventId, 'queued', true));
        $response = $this->controller->retry($this->request('POST', ['event_id' => $eventId]));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('queued', json_decode($response->getContent(), true)['status']);
    }

    public function testOversizedRequestIsRejectedBeforeJsonParsing(): void
    {
        $request = Request::create('https://publication.localhost/unfold/api/interactions/prepare', 'POST', [], [], [], [], str_repeat(' ', 1_000_001));
        self::assertSame(413, $this->controller->prepare($request)->getStatusCode());
    }

    /** @param array<string, mixed> $data */
    private function request(string $method = 'GET', array $data = []): Request
    {
        $data = ['coordinate' => $this->target->post->coordinate, '_token' => 'valid', ...$data];
        $request = $method === 'GET'
            ? Request::create('https://publication.localhost/unfold/api/interactions?' . http_build_query($data))
            : Request::create('https://publication.localhost/unfold/api/interactions/prepare', $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
        $request->attributes->set('_unfold_site', new PublicationSite('publication', $this->target->publicationCoordinate));
        return $request;
    }
}
