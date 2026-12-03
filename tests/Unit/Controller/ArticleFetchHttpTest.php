<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Api\ArticleFetchController;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class ArticleFetchHttpTest extends KernelTestCase
{
    /** @dataProvider payloads */
    public function testLegacyPostsCannotFetchOrRevealTargetState(string $payload): void
    {
        $kernel = self::bootKernel();
        $response = $kernel->handle(Request::create('/api/fetch-article', 'POST', content: $payload));

        self::assertSame(410, $response->getStatusCode());
        self::assertSame(
            ['success' => false, 'error' => 'Article fetching is unavailable'],
            json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public static function payloads(): iterable
    {
        yield 'coordinate' => [json_encode(['coordinate' => '30023:' . str_repeat('a', 64) . ':a:b'], JSON_THROW_ON_ERROR)];
        yield 'draft' => [json_encode(['coordinate' => '30024:' . str_repeat('a', 64) . ':private'], JSON_THROW_ON_ERROR)];
        yield 'event and hint' => [json_encode(['id' => str_repeat('b', 64), 'relays' => ['wss://hint.example']], JSON_THROW_ON_ERROR)];
        yield 'pinned target' => [json_encode(['coordinate' => '30023:' . str_repeat('a', 64) . ':a', 'event_id' => str_repeat('b', 64)], JSON_THROW_ON_ERROR)];
        yield 'invalid' => ['not json'];
    }

    public function testRouteRemainsPostOnly(): void
    {
        $kernel = self::bootKernel();
        self::assertSame(405, $kernel->handle(Request::create('/api/fetch-article', 'GET'))->getStatusCode());
    }

    protected static function createKernel(array $options = []): KernelInterface
    {
        return new ArticleFetchTestKernel($options['environment'] ?? 'test', $options['debug'] ?? true);
    }
}

final class ArticleFetchTestKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true, 'secret' => 'article-fetch-test']);
        $container->services()->set(ArticleFetchController::class)->autoconfigure()->public();
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import($this->getProjectDir() . '/src/Controller/Api/ArticleFetchController.php', 'attribute');
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . '/newsroom-article-fetch-' . getmypid() . '/' . $this->getEnvironment();
    }
}
