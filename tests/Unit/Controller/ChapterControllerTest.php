<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Reader\ChapterController;
use App\Entity\Event;
use App\Enum\KindsEnum;
use App\Repository\EventRepository;
use App\Repository\DeletedEventRepository;
use App\Repository\HiddenCoordinateRepository;
use App\Service\BooksChapterLookup;
use App\Service\EventWorkspace\EventPreviewAccessPolicy;
use App\Service\Graph\RecordIdentityService;
use App\Service\Nostr\NostrKeyService;
use App\Service\Reader\ArticleAccessService;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\UserMuteListService;
use App\Util\CommonMark\Converter;
use nostriphant\NIP19\Bech32;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Bundle\SecurityBundle\Security;
use Psr\Log\NullLogger;

final class ChapterControllerTest extends TestCase
{
    public function testDbHitRendersStandaloneChapterWithoutParentLookup(): void
    {
        $pubkey = str_repeat('a', 64);
        $chapter = $this->makeEvent(KindsEnum::PUBLICATION_CONTENT->value, $pubkey, 'intro', [
            ['d', 'intro'],
            ['title', 'Intro chapter'],
            ['summary', 'Summary'],
        ], '= Intro');

        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())
            ->method('findByNaddr')
            ->with(KindsEnum::PUBLICATION_CONTENT->value, $pubkey, 'intro')
            ->willReturn($chapter);
        $repository->expects(self::never())->method('findReferencingEvents');

        $converter = $this->createMock(Converter::class);
        $converter->expects(self::once())->method('withLocalRendering')
            ->willReturnCallback(static fn (callable $render): mixed => $render());
        $converter->expects(self::once())
            ->method('convertAsciiDocToHTML')
            ->with('= Intro')
            ->willReturn('<h1>Intro</h1>');

        $booksLookup = $this->createMock(BooksChapterLookup::class);
        $booksLookup->expects(self::never())->method('findLocally');

        $controller = $this->makeController();
        $response = $controller->show(
            $this->encodeNaddr(KindsEnum::PUBLICATION_CONTENT->value, $pubkey, 'intro'),
            $repository,
            $booksLookup,
            $converter,
            $this->createMock(LoggerInterface::class),
        );

        self::assertSame('rendered:chapter/show.html.twig', $response->getContent());
        self::assertSame('<h1>Intro</h1>', $controller->renderedParameters['content']);
        self::assertSame('Intro chapter', $controller->renderedParameters['title']);
        self::assertArrayNotHasKey('parentPublication', $controller->renderedParameters);
    }

    /** @dataProvider chapterVisibility */
    public function testDbAndBooksMissRendersLocalMissWithoutDispatch(bool $hidden): void
    {
        $pubkey = str_repeat('a', 64);
        $naddr = $this->encodeNaddr(KindsEnum::PUBLICATION_CONTENT->value, $pubkey, 'missing');

        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())
            ->method('findByNaddr')
            ->with(KindsEnum::PUBLICATION_CONTENT->value, $pubkey, 'missing')
            ->willReturn(null);
        $repository->expects(self::never())->method('findReferencingEvents');

        $converter = $this->createMock(Converter::class);
        $converter->expects(self::never())->method('convertAsciiDocToHTML');
        $booksLookup = $this->createMock(BooksChapterLookup::class);
        $booksLookup->expects(self::once())->method('findLocally')
            ->with($pubkey, 'missing')->willReturn(null);

        $coordinates = $this->createMock(HiddenCoordinateRepository::class);
        $coordinates->expects(self::once())->method('isHidden')
            ->with('30041:' . $pubkey . ':missing')->willReturn($hidden);
        $controller = $this->makeController($coordinates);
        $response = $controller->show(
            $naddr,
            $repository,
            $booksLookup,
            $converter,
            $this->createMock(LoggerInterface::class),
        );

        self::assertSame('rendered:chapter/loading.html.twig', $response->getContent());
        self::assertSame($naddr, $controller->renderedParameters['naddr']);
        self::assertSame('30041:' . $pubkey . ':missing', $controller->renderedParameters['coordinate']);
        self::assertSame(!$hidden, $controller->renderedParameters['canFetch']);
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public static function chapterVisibility(): iterable
    {
        yield 'visible public coordinate' => [false];
        yield 'hidden coordinate' => [true];
    }

    public function testDbMissRendersBooksIndexChapterWithoutDispatchingFetch(): void
    {
        $pubkey = str_repeat('b', 64);
        $chapter = $this->makeEvent(KindsEnum::PUBLICATION_CONTENT->value, $pubkey, 'intro', [
            ['d', 'intro'],
            ['title', 'Books chapter'],
        ], '= Books chapter');
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())->method('findByNaddr')->willReturn(null);
        $booksLookup = $this->createMock(BooksChapterLookup::class);
        $booksLookup->expects(self::once())->method('findLocally')
            ->with($pubkey, 'intro')->willReturn($chapter);
        $converter = $this->createMock(Converter::class);
        $converter->expects(self::once())->method('withLocalRendering')
            ->willReturnCallback(static fn (callable $render): mixed => $render());
        $converter->expects(self::once())->method('convertAsciiDocToHTML')
            ->with('= Books chapter')->willReturn('<h1>Books chapter</h1>');

        $controller = $this->makeController();
        $response = $controller->show(
            $this->encodeNaddr(KindsEnum::PUBLICATION_CONTENT->value, $pubkey, 'intro'),
            $repository,
            $booksLookup,
            $converter,
            $this->createMock(LoggerInterface::class),
        );

        self::assertSame('rendered:chapter/show.html.twig', $response->getContent());
        self::assertSame($chapter, $controller->renderedParameters['chapter']);
        self::assertSame('Books chapter', $controller->renderedParameters['title']);
    }

    public function testLocalChapterUsesFullConverterWithoutReplacingItsOutput(): void
    {
        $pubkey = str_repeat('a', 64);
        $referenced = $this->encodeNaddr(30041, str_repeat('b', 64), 'other:part');
        $chapter = $this->makeEvent(30041, $pubkey, 'intro', [['d', 'intro']], 'See nostr:' . $referenced);
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findByNaddr')->willReturn($chapter);
        $converter = $this->createMock(Converter::class);
        $converter->expects(self::once())->method('withLocalRendering')
            ->willReturnCallback(static fn (callable $render): mixed => $render());
        $converter->expects(self::once())->method('convertAsciiDocToHTML')
            ->with('See nostr:' . $referenced)
            ->willReturn('<div class="nostr-deferred-embed" data-nostr-bech="' . $referenced . '" data-nostr-type="naddr"></div><span class="math">x</span>');
        $controller = $this->makeController();
        $controller->show(
            $this->encodeNaddr(30041, $pubkey, 'intro'),
            $repository,
            $this->createMock(BooksChapterLookup::class),
            $converter,
            $this->createMock(LoggerInterface::class),
        );
        self::assertStringContainsString('nostr-deferred-embed', $controller->renderedParameters['content']);
        self::assertStringContainsString('<span class="math">x</span>', $controller->renderedParameters['content']);
    }

    public function testChapterWithEmptySignedIdentifierCanBeRead(): void
    {
        $pubkey = str_repeat('a', 64);
        $chapter = $this->makeEvent(30041, $pubkey, '', [['d', '']], 'Content');
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())->method('findByNaddr')->with(30041, $pubkey, '')->willReturn($chapter);
        $converter = $this->createMock(Converter::class);
        $converter->expects(self::once())->method('withLocalRendering')
            ->willReturnCallback(static fn (callable $render): mixed => $render());
        $converter->expects(self::once())->method('convertAsciiDocToHTML')->willReturn('<p>Content</p>');
        $controller = $this->makeController();
        $response = $controller->show($this->encodeNaddr(30041, $pubkey, ''), $repository, $this->createMock(BooksChapterLookup::class), $converter, new NullLogger());
        self::assertSame('rendered:chapter/show.html.twig', $response->getContent());
    }

    public function testNonChapterNaddrRedirectsToGenericEventRoute(): void
    {
        $naddr = $this->encodeNaddr(KindsEnum::LONGFORM->value, str_repeat('c', 64), 'article');

        $controller = $this->makeController();
        $response = $controller->show(
            $naddr,
            $this->createMock(EventRepository::class),
            $this->createMock(BooksChapterLookup::class),
            $this->createMock(Converter::class),
            $this->createMock(LoggerInterface::class),
        );

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/__redirect/nevent?nevent=' . rawurlencode($naddr), $response->getTargetUrl());
    }

    private function makeController(?HiddenCoordinateRepository $coordinates = null): ChapterController
    {
        $authors = $this->createMock(ContentAuthorAccessPolicy::class);
        $access = new EventPreviewAccessPolicy(
            $authors,
            $this->createMock(DeletedEventRepository::class),
            $coordinates ?? $this->createMock(HiddenCoordinateRepository::class),
            new RecordIdentityService(),
            $this->createMock(Security::class),
            $this->createMock(UserMuteListService::class),
            new NostrKeyService(),
            new NullLogger(),
            (new \ReflectionClass(ArticleAccessService::class))->newInstanceWithoutConstructor(),
        );
        return new class($authors, $access) extends ChapterController {
            public array $renderedParameters = [];

            public function render(string $view, array $parameters = [], ?Response $response = null): Response
            {
                $this->renderedParameters = $parameters;

                return $response ?? new Response('rendered:' . $view);
            }

            public function redirectToRoute(string $route, array $parameters = [], int $status = 302): RedirectResponse
            {
                $query = http_build_query($parameters);

                return new RedirectResponse('/__redirect/' . $route . ($query !== '' ? '?' . $query : ''), $status);
            }
        };
    }

    private function makeEvent(int $kind, string $pubkey, string $slug, array $tags, string $content = ''): Event
    {
        $event = new Event();
        $event->setId(str_repeat(substr($pubkey, 0, 1), 64));
        $event->setKind($kind);
        $event->setPubkey($pubkey);
        $event->setContent($content);
        $event->setCreatedAt(123);
        $event->setTags($tags);
        $event->setSig(str_repeat('f', 128));
        $event->setDTag($slug);

        return $event;
    }

    private function encodeNaddr(int $kind, string $pubkey, string $identifier): string
    {
        return (string) Bech32::naddr(
            kind: $kind,
            pubkey: $pubkey,
            identifier: $identifier,
        );
    }
}
