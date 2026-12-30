<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig\Components\Organisms;

use App\Repository\EventRepository;
use App\Entity\Event;
use App\Service\Cache\RedisCacheService;
use App\Service\Nostr\NostrLinkParser;
use App\Twig\Components\Organisms\Comments;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class CommentsTest extends TestCase
{
    public function testLoadCommentsNormalizesProfilesFromMercurePayload(): void
    {
        $component = new Comments(
            new NostrLinkParser($this->createMock(LoggerInterface::class)),
            $this->createMock(RedisCacheService::class),
            $this->createMock(EventRepository::class),
            new NullLogger(),
        );

        $rootAuthor = str_repeat('a', 64);
        $replyAuthor = str_repeat('b', 64);
        $replyId = str_repeat('c', 64);
        $rootId = str_repeat('d', 64);

        $component->loadComments(json_encode([
            'comments' => [
                [
                    'id' => $rootId,
                    'kind' => 1111,
                    'pubkey' => $rootAuthor,
                    'content' => 'Root comment',
                    'created_at' => 100,
                    'tags' => [
                        ['A', '30023:' . $rootAuthor . ':article'],
                    ],
                    'sig' => str_repeat('e', 128),
                ],
                [
                    'id' => $replyId,
                    'kind' => 1111,
                    'pubkey' => $replyAuthor,
                    'content' => 'Reply comment',
                    'created_at' => 101,
                    'tags' => [
                        ['K', '30023'],
                        ['A', '30023:' . $rootAuthor . ':article'],
                        ['P', $rootAuthor],
                        ['k', '1111'],
                        ['e', $rootId],
                        ['p', $rootAuthor],
                    ],
                    'sig' => str_repeat('f', 128),
                ],
            ],
            'profiles' => [
                $rootAuthor => [
                    'display_name' => 'Root Name',
                    'name' => 'root',
                ],
                $replyAuthor => [
                    'display_name' => 'Reply Name',
                    'name' => 'reply',
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        self::assertInstanceOf(\stdClass::class, $component->authorsMetadata[$rootAuthor]);
        self::assertSame('Root Name', $component->authorsMetadata[$rootAuthor]->display_name);
        self::assertSame(['Root Name'], $component->replyingTo[$replyId]);
        self::assertSame($rootAuthor, $component->parentPreview[$replyId]['pubkey']);
        self::assertFalse($component->loading);
    }

    public function testLoadCommentsAggregatesReactionsAndRemovesThemFromList(): void
    {
        $component = new Comments(
            new NostrLinkParser($this->createMock(LoggerInterface::class)),
            $this->createMock(RedisCacheService::class),
            $this->createMock(EventRepository::class),
            new NullLogger(),
        );

        $articleAuthor = str_repeat('a', 64);
        $coordinate = '30023:' . $articleAuthor . ':article';
        $component->current = $coordinate;

        $component->loadComments(json_encode([
            'comments' => [
                $this->commentEvent(str_repeat('1', 64), str_repeat('b', 64), 'Visible comment', $coordinate),
                $this->reactionEvent(str_repeat('2', 64), str_repeat('c', 64), '+', $coordinate),
                $this->reactionEvent(str_repeat('3', 64), str_repeat('c', 64), '+', $coordinate),
                $this->reactionEvent(str_repeat('4', 64), str_repeat('d', 64), '', $coordinate),
                $this->reactionEvent(str_repeat('5', 64), str_repeat('e', 64), '-', $coordinate),
                $this->reactionEvent(str_repeat('6', 64), str_repeat('f', 64), '🔥', $coordinate),
                $this->reactionEvent(str_repeat('7', 64), str_repeat('f', 64), '🔥', $coordinate),
                $this->reactionEvent(
                    str_repeat('8', 64),
                    str_repeat('8', 64),
                    ':party:',
                    $coordinate,
                    [['emoji', 'party', 'https://example.com/party.png']]
                ),
                $this->reactionEvent(
                    str_repeat('9', 64),
                    str_repeat('9', 64),
                    ':party:',
                    $coordinate,
                    [['emoji', 'party', 'https://example.com/party.png']]
                ),
                $this->reactionEvent(str_repeat('0', 64), str_repeat('1', 64), '+', '30023:' . str_repeat('2', 64) . ':other'),
            ],
            'profiles' => [],
        ], JSON_THROW_ON_ERROR));

        self::assertCount(1, $component->list);
        self::assertSame(1111, $component->list[0]['kind']);

        self::assertArrayHasKey('+', $component->reactions);
        self::assertTrue($component->reactions['+']['isLike']);
        self::assertSame(2, $component->reactions['+']['count']);
        self::assertNull($component->reactions['+']['emoji']);

        self::assertArrayHasKey('🔥', $component->reactions);
        self::assertFalse($component->reactions['🔥']['isLike']);
        self::assertSame('🔥', $component->reactions['🔥']['emoji']);
        self::assertSame(1, $component->reactions['🔥']['count']);

        self::assertArrayHasKey(':party:', $component->reactions);
        self::assertSame(2, $component->reactions[':party:']['count']);
        self::assertSame([
            'shortcode' => 'party',
            'url' => 'https://example.com/party.png',
        ], $component->reactions[':party:']['custom']);

        self::assertArrayNotHasKey('-', $component->reactions);
        self::assertFalse($component->loading);
    }

    public function testMountReadsCommentsAndReplyProfilesLocally(): void
    {
        $author = str_repeat('a', 64);
        $referenced = str_repeat('b', 64);
        $coordinate = '30023:' . $author . ':article';
        $comment = new Event();
        $comment->setId(str_repeat('c', 64));
        $comment->setKind(1111);
        $comment->setPubkey($author);
        $comment->setContent('Local reply');
        $comment->setTags([['A', $coordinate], ['k', '1111'], ['p', $referenced]]);

        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())->method('findCommentsByCoordinate')
            ->with($coordinate, null, 500, 5000)->willReturn([$comment]);
        $cache = $this->createMock(RedisCacheService::class);
        $cache->expects(self::exactly(2))->method('getMultipleMetadata')
            ->willReturnCallback(static function (array $pubkeys, bool $refreshOnMiss) use ($author, $referenced): array {
                self::assertFalse($refreshOnMiss);
                return match ($pubkeys) {
                    [$author] => [$author => (object) ['display_name' => 'Author']],
                    [$referenced] => [$referenced => (object) ['display_name' => 'Referenced']],
                    default => throw new \LogicException('Unexpected profile lookup'),
                };
            });
        $component = new Comments(new NostrLinkParser($this->createMock(LoggerInterface::class)), $cache, $repository, new NullLogger());

        $component->mount($coordinate, $author);

        self::assertFalse($component->loading);
        self::assertSame('Local reply', $component->list[0]['content']);
        self::assertSame(['Referenced'], $component->replyingTo[$comment->getId()]);
        self::assertSame('Author', $component->authorsMetadata[$author]->display_name);
    }

    public function testMountWithNoLocalCommentsFinishesWithoutMetadataLookup(): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())->method('findCommentsByCoordinate')->willReturn([]);
        $cache = $this->createMock(RedisCacheService::class);
        $cache->expects(self::never())->method('getMultipleMetadata');
        $component = new Comments(new NostrLinkParser($this->createMock(LoggerInterface::class)), $cache, $repository, new NullLogger());

        $component->mount('missing');

        self::assertSame([], $component->list);
        self::assertFalse($component->loading);
        self::assertFalse($component->loadFailed);
    }

    public function testMountHydratesZapSenderLocally(): void
    {
        $recipient = str_repeat('a', 64);
        $sender = str_repeat('b', 64);
        $zap = new Event();
        $zap->setId(str_repeat('c', 64));
        $zap->setKind(9735);
        $zap->setPubkey($recipient);
        $zap->setTags([['description', '{"tags":[]}'], ['P', $sender]]);
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findCommentsByCoordinate')->willReturn([$zap]);
        $cache = $this->createMock(RedisCacheService::class);
        $cache->expects(self::once())->method('getMultipleMetadata')
            ->with([$recipient, $sender], false)
            ->willReturn([$sender => (object) ['display_name' => 'Zapper']]);
        $component = new Comments(new NostrLinkParser($this->createMock(LoggerInterface::class)), $cache, $repository, new NullLogger());

        $component->mount('coordinate');

        self::assertSame($sender, $component->zappers[$zap->getId()]);
        self::assertSame('Zapper', $component->authorsMetadata[$sender]->display_name);
    }

    public function testDatabaseFailureIsLoggedAndNotReportedAsSuccessfulEmptyRead(): void
    {
        $failure = new \RuntimeException('Database unavailable');
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findCommentsByCoordinate')->willThrowException($failure);
        $cache = $this->createMock(RedisCacheService::class);
        $cache->expects(self::never())->method('getMultipleMetadata');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Unable to load locally available comments.',
            ['coordinate' => 'missing', 'exception' => $failure],
        );
        $component = new Comments(new NostrLinkParser(new NullLogger()), $cache, $repository, $logger);

        $component->mount('missing');

        self::assertTrue($component->loadFailed);
        self::assertFalse($component->loading);
        self::assertSame([], $component->list);

        $component->loadComments('{"comments":[],"profiles":{}}');
        self::assertFalse($component->loadFailed);
    }

    public function testTemplateDistinguishesLocalEmptyAndFailedReads(): void
    {
        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(dirname(__DIR__, 5) . '/templates'));
        $twig->addFilter(new \Twig\TwigFilter('trans', static fn (string $key): string => $key));
        $twig->addFunction(new \Twig\TwigFunction('stimulus_controller', static fn (): string => ''));
        $twig->addFunction(new \Twig\TwigFunction('stimulus_target', static fn (): string => ''));
        $twig->addFunction(new \Twig\TwigFunction('ux_icon', static fn (): string => ''));
        $attributes = new class {
            public function defaults(mixed $value): self { return $this; }
            public function __toString(): string { return ''; }
        };
        $context = [
            'attributes' => $attributes, 'current' => 'missing', 'loading' => false,
            'list' => [], 'reactions' => [], 'loadFailed' => false,
        ];
        $empty = $twig->render('components/Organisms/Comments.html.twig', $context);
        self::assertStringContainsString('comments.noLocalComments', $empty);
        self::assertStringNotContainsString('comments.noComments', $empty);
        self::assertStringNotContainsString('comments.localLoadFailed', $empty);

        $context['loadFailed'] = true;
        $failed = $twig->render('components/Organisms/Comments.html.twig', $context);
        self::assertStringContainsString('comments.localLoadFailed', $failed);
        self::assertStringContainsString('role="alert"', $failed);
        self::assertStringNotContainsString('comments.noLocalComments', $failed);
    }

    /**
     * @return array{id: string, kind: int, pubkey: string, content: string, created_at: int, tags: array<int, array<int, string>>, sig: string}
     */
    private function commentEvent(string $id, string $pubkey, string $content, string $coordinate): array
    {
        return [
            'id' => $id,
            'kind' => 1111,
            'pubkey' => $pubkey,
            'content' => $content,
            'created_at' => 100,
            'tags' => [['A', $coordinate]],
            'sig' => str_repeat('a', 128),
        ];
    }

    /**
     * @param array<int, array<int, string>> $extraTags
     * @return array{id: string, kind: int, pubkey: string, content: string, created_at: int, tags: array<int, array<int, string>>, sig: string}
     */
    private function reactionEvent(string $id, string $pubkey, string $content, string $coordinate, array $extraTags = []): array
    {
        return [
            'id' => $id,
            'kind' => 7,
            'pubkey' => $pubkey,
            'content' => $content,
            'created_at' => 101,
            'tags' => array_merge([['a', $coordinate]], $extraTags),
            'sig' => str_repeat('b', 128),
        ];
    }
}
