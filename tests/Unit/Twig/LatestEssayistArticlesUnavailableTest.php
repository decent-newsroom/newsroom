<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use App\Entity\User;
use App\Enum\RolesEnum;
use App\Service\Essayist\EssayistFeedService;
use App\Twig\Components\Atoms\LatestEssayistArticles;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class LatestEssayistArticlesUnavailableTest extends TestCase
{
    public function testMemberSeesRelayCardsAndCachedAuthor(): void
    {
        $viewer = (new User())->setRoles([RolesEnum::ESSAYIST_MEMBER->value]);
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($viewer);
        $card = (object) ['id' => str_repeat('a', 64), 'pubkey' => 'author', 'title' => 'Essay', 'naddr' => 'naddr1', 'createdAt' => new \DateTimeImmutable()];
        $feed = $this->createMock(EssayistFeedService::class);
        $feed->expects(self::once())->method('latest')->with($viewer, 2)->willReturn([
            'articles' => [$card], 'authorsMetadata' => ['author' => (object) ['name' => 'Writer']],
        ]);
        $component = new LatestEssayistArticles($feed, $security, new NullLogger());
        $component->mount();
        $html = $this->render($component);
        self::assertStringContainsString('Essay', $html);
        self::assertStringContainsString('/essayist/read/' . str_repeat('a', 64), $html);
        self::assertStringContainsString('Writer', $html);
        self::assertStringNotContainsString('essayist.feed.unavailable', $html);
    }

    public function testFailureAndEmptyAreDistinctAndDeniedDoesNotFetch(): void
    {
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn((new User())->setRoles([RolesEnum::ESSAYIST_MEMBER->value]));
        $feed = $this->createMock(EssayistFeedService::class);
        $feed->method('latest')->willThrowException(new \RuntimeException('relay offline'));
        $component = new LatestEssayistArticles($feed, $security, new NullLogger());
        $component->mount();
        self::assertStringContainsString('essayist.feed.unavailable', $this->render($component));
        $empty = $this->createMock(EssayistFeedService::class);
        $empty->method('latest')->willReturn(['articles' => [], 'authorsMetadata' => []]);
        $component = new LatestEssayistArticles($empty, $security, new NullLogger());
        $component->mount();
        self::assertSame('', trim($this->render($component)));
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn(null);
        $feed = $this->createMock(EssayistFeedService::class);
        $feed->expects(self::never())->method('latest');
        $component = new LatestEssayistArticles($feed, $security, new NullLogger());
        $component->mount();
        self::assertSame('', trim($this->render($component)));
    }

    private function render(LatestEssayistArticles $component): string
    {
        $twig = new Environment(new FilesystemLoader(__DIR__ . '/../../../templates'), ['strict_variables' => true]);
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));
        $twig->addFunction(new TwigFunction('path', static fn (string $route, array $parameters): string => '/essayist/read/' . $parameters['eventId']));
        return $twig->render('components/Atoms/LatestEssayistArticles.html.twig', [
            'articles' => $component->articles, 'unavailable' => $component->unavailable,
        ]);
    }
}
