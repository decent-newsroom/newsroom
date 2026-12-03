<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Editor\TranslationHelperController;
use App\Dto\UserMetadata;
use App\Entity\Article;
use App\Enum\KindsEnum;
use App\Service\Cache\RedisCacheService;
use App\Service\Nostr\NostrIdentityService;
use App\Service\Nostr\NostrNip19Service;
use App\Service\Reader\ArticleAccessService;
use App\Service\Reader\ContentAuthorAccessPolicy;
use DecentNewsroom\NostrKernelBundle\Contract\Nip19\Nip19DecoderInterface;
use DecentNewsroom\NostrKernelBundle\Contract\Nip19\Nip19EncoderInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

final class TranslationHelperControllerTest extends TestCase
{
    private const AUTHOR = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const OTHER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public function testBothEndpointsRequireAuthentication(): void
    {
        foreach (['index', 'fetchArticle'] as $method) {
            $attributes = (new \ReflectionMethod(TranslationHelperController::class, $method))->getAttributes(IsGranted::class);
            self::assertSame('ROLE_USER', $attributes[0]->newInstance()->attribute);
        }
    }

    public function testNaddrImportsLatestLocalRawArticleWithoutProfileRefresh(): void
    {
        $raw = ['kind' => 30023, 'pubkey' => self::AUTHOR, 'tags' => [['d', 'a:slug']], 'content' => 'Original'];
        $article = (new Article())->setPubkey(self::AUTHOR);
        $article->setRaw($raw);
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())->method('findOneBy')->with(
            ['pubkey' => self::AUTHOR, 'slug' => 'a:slug', 'kind' => KindsEnum::LONGFORM],
            ['createdAt' => 'DESC', 'eventId' => 'ASC'],
        )->willReturn($article);
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->expects(self::once())->method('getMetadata')->with(self::AUTHOR, false)
            ->willReturn(new UserMetadata(name: 'Author'));
        $policy = $this->createMock(ContentAuthorAccessPolicy::class);
        $policy->expects(self::once())->method('assertReadable')->with(self::AUTHOR);
        $address = (new NostrNip19Service())->encodeAddr(self::AUTHOR, 'a:slug', 30023);

        $response = $this->controller($metadata, $policy)->fetchArticle(
            $this->request('nostr:' . $address), $this->manager($repository),
        );
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame([
            'success' => true, 'source' => 'database', 'coordinate' => '30023:' . self::AUTHOR . ':a:slug',
            'event' => $raw, 'author' => 'Author',
        ], json_decode((string) $response->getContent(), true));
    }

    public function testMissingOrRawlessArticleIsHonestLocalMiss(): void
    {
        foreach ([null, new Article()] as $article) {
            $repository = $this->createMock(EntityRepository::class);
            $repository->expects(self::once())->method('findOneBy')->willReturn($article);
            $metadata = $this->createMock(RedisCacheService::class);
            $metadata->expects(self::never())->method('getMetadata');
            $response = $this->controller($metadata)->fetchArticle(
                $this->request('30023:' . self::AUTHOR . ':slug'), $this->manager($repository),
            );
            self::assertSame(404, $response->getStatusCode());
            self::assertSame('local unavailable translated', json_decode((string) $response->getContent(), true)['error']);
        }
    }

    public function testInvalidInputAndUnsupportedKindNeverQueryDatabase(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::never())->method('findOneBy');
        $manager = $this->manager($repository);
        $controller = $this->controller();
        foreach ([[], ['input' => []], ['input' => 'naddr1invalid'], ['input' => '1.5:' . self::AUTHOR . ':slug'], ['input' => '30040:' . self::AUTHOR . ':slug']] as $payload) {
            $response = $controller->fetchArticle(new Request(content: json_encode($payload)), $manager);
            self::assertSame(400, $response->getStatusCode());
        }
        self::assertSame('unsupported kind translated', json_decode((string) $response->getContent(), true)['error']);
    }

    public function testDraftsAreAvailableOnlyToTheirOwner(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::never())->method('findOneBy');
        $response = $this->controller(viewer: self::OTHER)->fetchArticle(
            $this->request('30024:' . self::AUTHOR . ':slug'), $this->manager($repository),
        );
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('local unavailable translated', json_decode((string) $response->getContent(), true)['error']);

        $article = new Article();
        $article->setRaw(['content' => 'draft']);
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())->method('findOneBy')->with(
            ['pubkey' => self::AUTHOR, 'slug' => 'slug', 'kind' => KindsEnum::LONGFORM_DRAFT],
            ['createdAt' => 'DESC', 'eventId' => 'ASC'],
        )->willReturn($article);
        $response = $this->controller(viewer: self::AUTHOR)->fetchArticle(
            $this->request('30024:' . strtoupper(self::AUTHOR) . ':slug'), $this->manager($repository),
        );
        self::assertSame(200, $response->getStatusCode());
    }

    public function testExclusiveArticleRequiresAccess(): void
    {
        $article = (new Article())->setPubkey(self::AUTHOR)->setEssayistExclusive(true);
        $article->setRaw(['content' => 'exclusive']);
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($article);
        $response = $this->controller(viewer: self::OTHER)->fetchArticle(
            $this->request('30023:' . self::AUTHOR . ':slug'), $this->manager($repository),
        );
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('local unavailable translated', json_decode((string) $response->getContent(), true)['error']);
        $response = $this->controller(viewer: self::AUTHOR)->fetchArticle(
            $this->request('30023:' . self::AUTHOR . ':slug'), $this->manager($repository),
        );
        self::assertSame(200, $response->getStatusCode());
    }

    public function testSuppressedAuthorIsNotRead(): void
    {
        $policy = $this->createMock(ContentAuthorAccessPolicy::class);
        $policy->expects(self::once())->method('assertReadable')->with(self::AUTHOR)
            ->willThrowException(new NotFoundHttpException());
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::never())->method('findOneBy');

        $this->expectException(NotFoundHttpException::class);
        $this->controller(policy: $policy)->fetchArticle(
            $this->request('30023:' . self::AUTHOR . ':slug'), $this->manager($repository),
        );
    }

    public function testMetadataFailureIsLoggedAndFallsBackToNpub(): void
    {
        $article = new Article();
        $article->setRaw(['content' => 'article']);
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($article);
        $exception = new \RuntimeException('metadata unavailable');
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->expects(self::once())->method('getMetadata')->with(self::AUTHOR, false)->willThrowException($exception);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            'Translation helper could not read local author metadata.',
            ['pubkey' => self::AUTHOR, 'exception' => $exception],
        );

        $response = $this->controller(metadata: $metadata, logger: $logger)->fetchArticle(
            $this->request('30023:' . self::AUTHOR . ':slug'), $this->manager($repository),
        );
        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('npub1', json_decode((string) $response->getContent(), true)['author']);
    }

    private function controller(?RedisCacheService $metadata = null, ?ContentAuthorAccessPolicy $policy = null, string $viewer = self::OTHER, ?LoggerInterface $logger = null): TranslationHelperController
    {
        $identity = new NostrIdentityService(
            $this->createMock(Nip19DecoderInterface::class),
            $this->createMock(Nip19EncoderInterface::class),
        );
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $key): string => match ($key) {
            'translation_helper.local_unavailable' => 'local unavailable translated',
            'translation_helper.unsupported_kind' => 'unsupported kind translated',
            default => throw new \LogicException('Unexpected translation key: ' . $key),
        });
        $controller = new TranslationHelperController(
            $metadata ?? $this->createMock(RedisCacheService::class),
            $policy ?? $this->createMock(ContentAuthorAccessPolicy::class),
            new ArticleAccessService($identity),
            $translator,
            $logger ?? $this->createMock(LoggerInterface::class),
        );
        $storage = new TokenStorage();
        $storage->setToken(new UsernamePasswordToken(new InMemoryUser($viewer, null, ['ROLE_USER']), 'main', ['ROLE_USER']));
        $container = new Container();
        $container->set('security.token_storage', $storage);
        $controller->setContainer($container);
        return $controller;
    }

    private function manager(EntityRepository $repository): EntityManagerInterface
    {
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getRepository')->with(Article::class)->willReturn($repository);
        return $manager;
    }

    private function request(string $input): Request
    {
        return new Request(content: json_encode(['input' => $input], JSON_THROW_ON_ERROR));
    }
}
