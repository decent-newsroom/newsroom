<?php

declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class BooksApiKernel extends BaseKernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new MonologBundle();
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir().'/var/cache/books_api/'.$this->getEnvironment();
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->import($this->getProjectDir().'/config/books_runtime/services.yaml');
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import($this->getProjectDir().'/config/books_runtime/routes.yaml');
        $routes->add('books_service_liveness', '/healthz')
            ->controller([BooksApiHealthController::class, 'liveness'])
            ->methods(['GET']);
        $routes->add('books_service_readiness', '/readyz')
            ->controller([BooksApiHealthController::class, 'readiness'])
            ->methods(['GET']);
    }
}
