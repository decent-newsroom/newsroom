<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig\Components;

use App\Dto\CategoryDraft;
use App\Service\ReadingListWorkflowService;
use App\Twig\Components\ReadingListDraftComponent;
use App\Twig\Components\ReadingListQuickInputComponent;
use nostriphant\NIP19\Bech32;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\UX\LiveComponent\LiveResponder;

final class ReadingListInputActionsTest extends TestCase
{
    private const AUTHOR = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testDraftAddsMissingArticleWithoutRelayAccessAndPreservesWorkflow(): void
    {
        [$stack, $session] = $this->session();
        $draft = new CategoryDraft();
        $draft->articles = ['existing'];
        $draft->setWorkflowState('has_metadata');
        $session->set('read_wizard', $draft);

        $workflow = $this->createMock(ReadingListWorkflowService::class);
        $workflow->expects(self::once())->method('addArticles')->with($draft)
            ->willReturnCallback(static function (CategoryDraft $draft): void {
                $draft->setWorkflowState('has_articles');
            });
        $component = new ReadingListDraftComponent($stack, new NullLogger(), $workflow);
        $responder = new LiveResponder();
        $component->setLiveResponder($responder);
        $component->naddrInput = 'nostr:' . $this->naddr('missing:article');
        $component->addNaddr();

        $coordinate = '30023:' . self::AUTHOR . ':missing:article';
        self::assertSame(['existing', $coordinate], $session->get('read_wizard')->articles);
        self::assertSame('has_articles', $draft->getWorkflowState());
        self::assertSame($draft, $component->draft);
        self::assertSame('Added article: ' . $coordinate, $component->naddrSuccess);
        self::assertSame('', $component->naddrError);
        self::assertSame('', $component->naddrInput);
        self::assertSame([['event' => 'readingListUpdated', 'payload' => []]], $responder->getBrowserEventsToDispatch());

        $component->naddrInput = $this->naddr('missing:article');
        $component->addNaddr();
        self::assertSame(['existing', $coordinate], $draft->articles);
        self::assertSame('Article already in list.', $component->naddrSuccess);
        self::assertSame('', $component->naddrInput);
        self::assertCount(1, $responder->getBrowserEventsToDispatch());
    }

    public function testDraftCreatesSessionDraftForAnUnresolvedCoordinate(): void
    {
        [$stack, $session] = $this->session();
        $workflow = $this->createMock(ReadingListWorkflowService::class);
        $workflow->expects(self::once())->method('addArticles');
        $component = new ReadingListDraftComponent($stack, new NullLogger(), $workflow);
        $component->setLiveResponder(new LiveResponder());
        $component->naddrInput = $this->naddr('not-local');
        $component->addNaddr();

        self::assertSame(['30023:' . self::AUTHOR . ':not-local'], $session->get('read_wizard')->articles);
        self::assertSame($session->get('read_wizard'), $component->draft);
    }

    /** @dataProvider invalidDraftInputs */
    public function testDraftRejectsInvalidInputs(string $input, string $error): void
    {
        [$stack, $session] = $this->session();
        $workflow = $this->createMock(ReadingListWorkflowService::class);
        $workflow->expects(self::never())->method('addArticles');
        $component = new ReadingListDraftComponent($stack, new NullLogger(), $workflow);
        $component->naddrInput = $input;
        $component->addNaddr();

        self::assertSame($error, $component->naddrError);
        self::assertSame('', $component->naddrSuccess);
        self::assertSame($input, $component->naddrInput);
        self::assertNull($session->get('read_wizard'));
    }

    public static function invalidDraftInputs(): iterable
    {
        yield 'empty' => ['', 'Empty input.'];
        yield 'not naddr' => ['30023:bad', 'No naddr found.'];
        yield 'bad checksum' => ['naddr1invalid', 'Decode failed.'];
        yield 'wrong kind' => [self::naddr('article', 30040), 'Not a long-form article (kind 30040).'];
        yield 'missing identifier' => [self::naddr(''), 'Missing identifier (slug).'];
    }

    public function testQuickInputAddsMissingArticlesInOrderAndSkipsDuplicates(): void
    {
        [$stack, $session] = $this->session();
        $draft = new CategoryDraft();
        $draft->articles = ['prior'];
        $draft->setWorkflowState('has_metadata');
        $session->set('read_wizard', $draft);
        $component = new ReadingListQuickInputComponent($stack, new NullLogger());
        $responder = new LiveResponder();
        $component->setLiveResponder($responder);
        $coordinate = '30023:' . self::AUTHOR . ':missing:article';
        $other = '30023:' . self::AUTHOR . ':other';
        $component->input = implode("\n", [
            'nostr:' . $this->naddr('missing:article'),
            $coordinate,
            $other,
            'bad input',
        ]);
        $component->addMultiple();

        self::assertSame(['prior', $coordinate, $other], $session->get('read_wizard')->articles);
        self::assertSame('has_metadata', $draft->getWorkflowState());
        self::assertSame('Added 2 articles to reading list. (1 already in list)', $component->success);
        self::assertSame('Invalid format: bad input', $component->error);
        self::assertSame('', $component->input);
        self::assertSame([['event' => 'readingListUpdated', 'payload' => []]], $responder->getBrowserEventsToDispatch());

        $component->input = $this->naddr('missing:article');
        $component->addMultiple();
        self::assertSame(['prior', $coordinate, $other], $draft->articles);
        self::assertSame('', $component->success);
        self::assertSame($this->naddr('missing:article'), $component->input);
        self::assertCount(2, $responder->getBrowserEventsToDispatch());
    }

    public function testQuickInputCreatesSessionDraftForAnUnresolvedCoordinate(): void
    {
        [$stack, $session] = $this->session();
        $component = new ReadingListQuickInputComponent($stack, new NullLogger());
        $component->setLiveResponder(new LiveResponder());
        $component->input = $this->naddr('not-local');
        $component->addMultiple();

        $draft = $session->get('read_wizard');
        self::assertSame(['30023:' . self::AUTHOR . ':not-local'], $draft->articles);
        self::assertSame('My Reading List', $draft->title);
        self::assertNotSame('', $draft->slug);
        self::assertSame('empty', $draft->getWorkflowState());
    }

    public function testQuickInputPreservesExistingRawCoordinateValidation(): void
    {
        [$stack, $session] = $this->session();
        $component = new ReadingListQuickInputComponent($stack, new NullLogger());
        $component->setLiveResponder(new LiveResponder());
        $coordinate = '30040:' . strtoupper(self::AUTHOR) . ':index';
        $component->input = $coordinate;
        $component->addMultiple();

        self::assertSame([$coordinate], $session->get('read_wizard')->articles);
        self::assertSame('Added 1 article to reading list.', $component->success);
    }

    /** @dataProvider invalidQuickInputs */
    public function testQuickInputRejectsInvalidInputs(string $input, string $error): void
    {
        [$stack, $session] = $this->session();
        $component = new ReadingListQuickInputComponent($stack, new NullLogger());
        $component->input = $input;
        $component->addMultiple();

        self::assertSame($error, $component->error);
        self::assertSame('', $component->success);
        self::assertSame($input, $component->input);
        self::assertNull($session->get('read_wizard'));
    }

    public static function invalidQuickInputs(): iterable
    {
        yield 'empty' => ['', 'Please enter at least one naddr or coordinate.'];
        yield 'invalid format' => ['not a coordinate', 'Invalid format: not a coordinate'];
        yield 'bad checksum' => ['naddr1invalid', 'Failed to decode naddr'];
        yield 'wrong kind' => [self::naddr('article', 30040), 'Not a long-form article (kind 30040)'];
        yield 'missing identifier' => [self::naddr(''), 'Missing identifier'];
    }

    private static function naddr(string $identifier, int $kind = 30023): string
    {
        return (string) Bech32::naddr(
            kind: $kind,
            pubkey: self::AUTHOR,
            identifier: $identifier,
            relays: ['wss://untrusted-relay.example'],
        );
    }

    private function session(): array
    {
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($session);
        $stack = new RequestStack();
        $stack->push($request);

        return [$stack, $session];
    }
}
