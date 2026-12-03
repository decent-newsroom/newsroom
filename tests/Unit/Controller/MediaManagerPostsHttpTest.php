<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Api\MediaManagerApiController;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class MediaManagerPostsHttpTest extends KernelTestCase
{
    /** @dataProvider queries */
    public function testGetAlwaysFailsClosedWithoutReadingAnyDependencies(string $query): void
    {
        $response = self::bootKernel()->handle(Request::create('/api/media/posts' . $query, 'GET'));

        self::assertSame(503, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame(
            ['error' => 'Published media posts are locally unavailable', 'code' => 'local_unavailable'],
            json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public static function queries(): iterable
    {
        yield 'anonymous recent' => [''];
        yield 'author and filters' => ['?pubkey=' . str_repeat('a', 64) . '&kinds=20,34235&limit=1&filter=videos'];
        yield 'invalid inputs' => ['?pubkey=not-a-key&kinds=30024&limit=-1'];
    }

    public function testRouteIsGetOnly(): void
    {
        self::assertSame(405, self::bootKernel()->handle(Request::create('/api/media/posts', 'POST'))->getStatusCode());
    }

    protected static function createKernel(array $options = []): KernelInterface
    {
        return new MediaManagerPostsTestKernel($options['environment'] ?? 'test', $options['debug'] ?? true);
    }
}

final class MediaManagerPostsTestKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
    }

    public static function controllerWithoutDependencies(): MediaManagerApiController
    {
        $controller = (new \ReflectionClass(MediaManagerApiController::class))->newInstanceWithoutConstructor();
        $controller->setContainer(new \Symfony\Component\DependencyInjection\Container());
        return $controller;
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test' => true,
            'secret' => 'media-manager-posts-test',
            'property_info' => ['with_constructor_extractor' => false],
        ]);
        $container->services()->set(MediaManagerApiController::class)
            ->factory([self::class, 'controllerWithoutDependencies'])->autoconfigure()->public();
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import($this->getProjectDir() . '/src/Controller/Api/MediaManagerApiController.php', 'attribute');
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir() . '/var/cache/media-manager-posts-test-' . getmypid() . '/' . $this->getEnvironment();
    }
}
