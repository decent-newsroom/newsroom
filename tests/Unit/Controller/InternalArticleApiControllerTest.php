<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Internal\InternalArticleApiController;
use App\Entity\Article;
use App\Repository\ArticleRepository;
use App\Service\Internal\InternalArticlePresenter;
use App\Service\Search\ContentSearchService;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;

final class InternalArticleApiControllerTest extends TestCase
{
    private const PUBKEY = '82341f882b6eabcd2ba7f1ef90aad961cf074af15b9ef44a09f9d2a8fbfbe6a2';

    public function testGetReturnsFullArticleForCoordinateWithColonInSlug(): void
    {
        $coordinate = '30023:' . self::PUBKEY . ':herbs:tea';
        $article = new Article();
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::once())->method('findByCoordinates')
            ->with([['kind' => 30023, 'pubkey' => self::PUBKEY, 'slug' => 'herbs:tea']])
            ->willReturn([$coordinate => $article]);
        $presenter = $this->createMock(InternalArticlePresenter::class);
        $presenter->expects(self::once())->method('present')->with($article, true)
            ->willReturn(['coordinate' => $coordinate, 'content' => 'Full article']);

        $response = $this->controller($repository, $presenter)->get(new Request(['coordinate' => $coordinate]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['result' => ['coordinate' => $coordinate, 'content' => 'Full article']], json_decode($response->getContent(), true));
    }

    public function testGetRejectsInvalidCoordinatesAndReturnsNotFoundForValidMissingArticle(): void
    {
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::once())->method('findByCoordinates')->willReturn([]);
        $controller = $this->controller($repository);

        foreach (['bad', 'abc:' . self::PUBKEY . ':slug', '30023:invalid:slug', '30023:' . self::PUBKEY . ':'] as $coordinate) {
            self::assertSame(400, $controller->get(new Request(['coordinate' => $coordinate]))->getStatusCode());
        }

        self::assertSame(404, $controller->get(new Request(['coordinate' => '30023:' . self::PUBKEY . ':missing']))->getStatusCode());
    }

    public function testGetReturnsNotFoundForNonPublishedKindWithoutLookup(): void
    {
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::never())->method('findByCoordinates');
        $coordinate = '30024:' . self::PUBKEY . ':draft';

        $response = $this->controller($repository)->get(new Request(['coordinate' => $coordinate]));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(['error' => 'Article not found', 'coordinate' => $coordinate], json_decode($response->getContent(), true));
    }

    public function testByAuthorAcceptsHexAndNpubAndRejectsInvalidKeys(): void
    {
        $search = $this->createMock(ContentSearchService::class);
        $search->expects(self::exactly(2))->method('searchByAuthor')->with(self::PUBKEY, 12, 0)->willReturn([]);
        $presenter = $this->createMock(InternalArticlePresenter::class);
        $presenter->method('presentMany')->willReturn([]);
        $controller = $this->controller(presenter: $presenter, search: $search);
        $npub = PublicKey::fromHex(self::PUBKEY)->toBech32();

        foreach ([self::PUBKEY, $npub] as $author) {
            self::assertSame(200, $controller->byAuthor(new Request(['author' => $author]))->getStatusCode());
        }
        foreach (['invalid', 'npub1invalid'] as $author) {
            self::assertSame(400, $controller->byAuthor(new Request(['author' => $author]))->getStatusCode());
        }
    }

    private function controller(
        ?ArticleRepository $repository = null,
        ?InternalArticlePresenter $presenter = null,
        ?ContentSearchService $search = null,
    ): InternalArticleApiController {
        $controller = new InternalArticleApiController(
            $search ?? $this->createMock(ContentSearchService::class),
            $repository ?? $this->createMock(ArticleRepository::class),
            $presenter ?? $this->createMock(InternalArticlePresenter::class),
        );
        $controller->setContainer(new Container());

        return $controller;
    }
}
