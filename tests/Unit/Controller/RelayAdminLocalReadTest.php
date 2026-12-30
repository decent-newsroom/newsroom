<?php

declare(strict_types=1);

namespace App\Service\Admin {
    function fsockopen(...$args): never
    {
        throw new \LogicException('Relay socket probe attempted');
    }
}

namespace App\Tests\Unit\Controller {

use App\Controller\Administration\RelayAdminController;
use App\Entity\Event;
use App\Repository\EventRepository;
use App\Repository\RelayInformationRepository;
use App\Service\Admin\RelayAdminService;
use App\Service\Nostr\NostrRelayPool;
use App\Service\Nostr\RelayFilterStatsStore;
use App\Service\Nostr\RelayHealthStore;
use App\Service\Nostr\RelayRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class RelayAdminLocalReadTest extends TestCase
{
    public function testDashboardAndRepeatedJsonReadsNeverUseRelayTransport(): void
    {
        $event = new Event();
        $event->setId('event-id');
        $event->setPubkey('author');
        $event->setKind(30023);
        $event->setCreatedAt(123);
        $event->setTags([['d', 'article']]);
        $event->setContent('stored');
        $event->setSig('signature');
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::exactly(3))->method('findBy')
            ->willReturnCallback(static function ($criteria, $order, $limit) use ($event): array {
                self::assertSame(['kind' => [30023, 9802]], $criteria);
                self::assertSame(['created_at' => 'DESC'], $order);
                self::assertContains($limit, [20, 50]);
                return [$event];
            });
        [$service, $bus] = $this->service($repository, 100, 200);
        $controller = $this->getMockBuilder(RelayAdminController::class)
            ->setConstructorArgs([$service, $bus])->onlyMethods(['render'])->getMock();
        $controller->expects(self::once())->method('render')->willReturnCallback(
            static function (string $view, array $data): Response {
                self::assertSame('admin/relay/index.html.twig', $view);
                self::assertSame('unknown', $data['container_status']['strfry']['status']);
                self::assertNull($data['connectivity']['port_accessible']);
                self::assertSame(100, $data['connectivity']['last_success']);
                self::assertSame('stored', $data['recent_events'][0]['content']);
                return new Response('dashboard');
            },
        );
        $controller->setContainer(new Container());
        self::assertSame('dashboard', $controller->index()->getContent());
        for ($i = 0; $i < 2; ++$i) {
            $status = json_decode($controller->status()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertNull($status['connectivity']['container_running']);
            self::assertNull($status['connectivity']['port_accessible']);
            self::assertSame(200, $status['connectivity']['last_failure']);
            self::assertSame('ws://strfry:7777', $status['config']['relay_url']);
            $events = $controller->events();
            self::assertSame('local-database', $events->headers->get('X-Event-Source'));
            self::assertSame([[
                'id' => 'event-id', 'pubkey' => 'author', 'created_at' => 123, 'kind' => 30023,
                'tags' => [['d', 'article']], 'content' => 'stored', 'sig' => 'signature',
            ]], json_decode($events->getContent(), true, flags: JSON_THROW_ON_ERROR));
            $stats = json_decode($controller->stats()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertNull($stats['total_events']);
            self::assertNull($stats['relay_accessible']);
            self::assertSame('unavailable', $stats['source']);
        }
        self::assertFalse(json_decode($controller->triggerSync()->getContent(), true, flags: JSON_THROW_ON_ERROR)['success']);
    }

    public function testMissingObservationsAndDatabaseErrorsAreNotSuccessShaped(): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findBy')->willThrowException(new \RuntimeException('database unavailable'));
        [$service] = $this->service($repository);
        self::assertNull($service->testConnectivity()['last_success']);
        self::assertNull($service->testConnectivity()['last_failure']);
        $this->expectExceptionMessage('database unavailable');
        $service->getRecentEvents();
    }

    public function testAuthenticatedHttpGetsAndPollingStayLocal(): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::exactly(3))->method('findBy')->willReturn([]);
        [$service, $bus] = $this->service($repository);
        $kernel = new RelayAdminReadTestKernel('test', true);
        $kernel->boot();
        $controller = $this->getMockBuilder(RelayAdminController::class)
            ->setConstructorArgs([$service, $bus])->onlyMethods(['render'])->getMock();
        $controller->method('render')->willReturn(new Response('dashboard'));
        $controller->setContainer($kernel->getContainer());
        $kernel->getContainer()->set(RelayAdminController::class, $controller);

        self::assertSame(401, $kernel->handle(Request::create('/admin/relay/status'))->getStatusCode());
        $nonAdmin = Request::create('/admin/relay/events', 'GET', server: ['PHP_AUTH_USER' => 'reader', 'PHP_AUTH_PW' => 'password']);
        self::assertSame(403, $kernel->handle($nonAdmin)->getStatusCode());
        foreach (['/admin/relay', '/admin/relay/status', '/admin/relay/events', '/admin/relay/status', '/admin/relay/events', '/admin/relay/stats', '/admin/relay/pool'] as $url) {
            $request = Request::create($url, 'GET', server: ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'password']);
            $response = $kernel->handle($request);
            self::assertSame(200, $response->getStatusCode(), $url . ': ' . $response->getContent());
            if ($url === '/admin/relay/events') {
                self::assertSame('local-database', $response->headers->get('X-Event-Source'));
                self::assertSame([], json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
            }
        }
        $kernel->shutdown();
    }

    public function testRoutesAndAdminAccessRemainProtected(): void
    {
        $class = new \ReflectionClass(RelayAdminController::class);
        self::assertSame('/admin/relay', $class->getAttributes(Route::class)[0]->newInstance()->path);
        foreach (['status', 'events', 'stats', 'poolStatus'] as $method) {
            self::assertSame(['GET'], $class->getMethod($method)->getAttributes(Route::class)[0]->newInstance()->methods);
        }
        self::assertSame(['POST'], $class->getMethod('triggerSync')->getAttributes(Route::class)[0]->newInstance()->methods);
        foreach (['nip11Index', 'nip11Refresh', 'filtersIndex', 'gatewayStatus', 'muteRelay', 'unmuteRelay', 'resetRelayHealth'] as $method) {
            self::assertTrue($class->hasMethod($method), $method);
        }
        foreach (['directoryIndex', 'monitorsIndex', 'trustMonitor', 'untrustMonitor'] as $method) {
            self::assertFalse($class->hasMethod($method), $method);
        }
        $security = file_get_contents(dirname(__DIR__, 3) . '/config/packages/security.yaml');
        self::assertStringContainsString('path: ^/admin, roles: ROLE_ADMIN', $security);
    }

    public function testDashboardFilterDoesNotPollOrConnectToRelays(): void
    {
        $root = dirname(__DIR__, 3);
        $template = file_get_contents($root . '/templates/admin/relay/index.html.twig');
        self::assertStringContainsString('data-controller="admin--relay-filter"', $template);
        self::assertStringContainsString("'relay_admin.observation_notice'|trans", $template);
        self::assertStringContainsString("'relay_admin.local_events'|trans", $template);
        $filter = file_get_contents($root . '/assets/controllers/admin/relay_filter_controller.js');
        self::assertDoesNotMatchRegularExpression('/\\b(fetch|WebSocket|EventSource|setInterval|setTimeout)\\s*\\(/', $filter);
    }

    private function service(EventRepository $repository, ?int $success = null, ?int $failure = null): array
    {
        $registry = $this->createMock(RelayRegistry::class);
        $registry->method('getLocalRelay')->willReturn('ws://strfry:7777');
        $registry->method('getAll')->willReturn([]);
        $registry->method('getAllUrls')->willReturn([]);
        $health = $this->createMock(RelayHealthStore::class);
        $health->method('getHealth')->willReturn(['last_success' => $success, 'last_failure' => $failure]);
        $health->method('getHealthForRelays')->willReturn([]);
        $pool = $this->createMock(NostrRelayPool::class);
        $pool->expects(self::never())->method('executeRequest');
        $pool->method('getStats')->willReturn(['active_connections' => 0, 'relays' => []]);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');

        return [new RelayAdminService(
            new NullLogger(), $registry, $health, $pool, $this->createMock(\Redis::class),
            $this->createMock(RelayInformationRepository::class),
            $this->createMock(RelayFilterStatsStore::class), $repository,
        ), $bus];
    }
}

final class RelayAdminReadTestKernel extends Kernel
    {
        use MicroKernelTrait;

        public function registerBundles(): iterable
        {
            yield new FrameworkBundle();
            yield new SecurityBundle();
        }

        private function configureContainer(ContainerConfigurator $container): void
        {
            $container->extension('framework', [
                'test' => true,
                'secret' => 'relay-admin-test',
                'property_info' => ['with_constructor_extractor' => false],
            ]);
            $container->extension('security', [
                'password_hashers' => ['Symfony\Component\Security\Core\User\InMemoryUser' => ['algorithm' => 'plaintext']],
                'providers' => ['memory' => ['memory' => ['users' => [
                    'admin' => ['password' => 'password', 'roles' => ['ROLE_ADMIN']],
                    'reader' => ['password' => 'password', 'roles' => ['ROLE_USER']],
                ]]]],
                'firewalls' => ['main' => ['http_basic' => true, 'provider' => 'memory']],
                'access_control' => [['path' => '^/admin', 'roles' => 'ROLE_ADMIN']],
            ]);
            $container->services()->set(RelayAdminController::class)->synthetic()->public();
        }

        private function configureRoutes(RoutingConfigurator $routes): void
        {
            $routes->import($this->getProjectDir() . '/src/Controller/Administration/RelayAdminController.php', 'attribute');
        }

        public function getProjectDir(): string
        {
            return dirname(__DIR__, 3);
        }

        public function getCacheDir(): string
        {
            return $this->getProjectDir() . '/var/cache/relay-admin-read-test-' . getmypid();
    }
    }
}
