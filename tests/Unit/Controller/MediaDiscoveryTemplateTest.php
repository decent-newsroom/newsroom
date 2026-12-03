<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Dto\UserMetadata;
use App\Service\Cache\RedisCacheService;
use App\Service\ProfileUpdateDispatcher;
use App\Twig\Components\Molecules\UserFromNpub;
use App\Twig\Filters;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\UX\TwigComponent\TwigComponentBundle;

final class MediaDiscoveryTemplateTest extends KernelTestCase
{
    private const AUTHOR = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testCollectionTabRendersLocalAuthorWithoutDispatch(): void
    {
        self::bootKernel();
        $cache = $this->createMock(RedisCacheService::class);
        $cache->expects(self::once())->method('getMetadata')->with(self::AUTHOR, false)
            ->willReturn(UserMetadata::createDefault(self::AUTHOR));
        $dispatcher = $this->createMock(ProfileUpdateDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        self::getContainer()->set(RedisCacheService::class, $cache);
        self::getContainer()->set(ProfileUpdateDispatcher::class, $dispatcher);

        $html = self::getContainer()->get('twig')->render('media/tabs/_collections.html.twig', [
            'collections' => [[
                'kind' => 30006, 'slug' => 'photos', 'pubkey' => self::AUTHOR,
                'title' => 'Photos', 'summary' => null, 'typeKey' => 'media.collections.pictures',
                'itemCount' => 1,
            ]],
        ]);
        self::assertStringContainsString('media-tab-content', $html);
        self::assertStringContainsString('Photos', $html);
        self::assertStringContainsString('/p/npub1', $html);
    }

    protected static function createKernel(array $options = []): KernelInterface
    {
        return new MediaDiscoveryTemplateTestKernel('test', true);
    }
}

final class MediaDiscoveryTemplateTestKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new TwigComponentBundle();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test' => true, 'secret' => 'media-template-test',
            'translator' => ['fallbacks' => ['en']],
            'property_info' => ['with_constructor_extractor' => true],
        ]);
        $container->extension('twig', [
            'default_path' => '%kernel.project_dir%/templates', 'strict_variables' => true,
        ]);
        $container->extension('twig_component', [
            'anonymous_template_directory' => 'components/',
            'defaults' => ['App\\Twig\\Components\\' => 'components/'],
        ]);
        $services = $container->services();
        $services->set(RedisCacheService::class)->synthetic()->public();
        $services->set(ProfileUpdateDispatcher::class)->synthetic()->public();
        $services->set(UserFromNpub::class)->autowire()->autoconfigure();
        $services->set(Filters::class)->autoconfigure();
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('curation-set', '/curation/{kind}/{npub}/{slug}');
        $routes->add('author-profile', '/p/{npub}');
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir() . '/var/cache/media-discovery-template-test-' . getmypid() . '/' . $this->getEnvironment();
    }

    public function getLogDir(): string
    {
        return $this->getProjectDir() . '/var/log/media-discovery-template-test-' . getmypid();
    }
}
