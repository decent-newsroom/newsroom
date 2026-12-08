<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Essayist;

use App\Entity\User;
use App\Controller\EssayistArticleController;
use App\Enum\RolesEnum;
use App\Factory\ArticleFactory;
use App\Repository\EventRepository;
use App\Repository\ArticleRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Essayist\EssayistFeedService;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrSigner;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\UserMuteListService;
use App\Util\CommonMark\Converter;
use DecentNewsroom\NostrClientBundle\Infrastructure\Innis\InnisNostrClientFactory;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use Innis\Nostr\Core\Infrastructure\Adapter\Secp256k1SignatureAdapter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class EssayistRelayIntegrationTest extends TestCase
{
    /** @dataProvider relayOutcomes */
    public function testRealClientSubscriptionAndDetail(string $outcome): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_exec') || !is_executable('/bin/true')) {
            self::markTestSkipped('pcntl is required for the controlled relay');
        }
        $signer = new NostrSigner(Secp256k1SignatureAdapter::create());
        $event = $signer->signWithPrivateKey(30023, [['d', 'unprojected'], ['title', 'Relay revision']], 'relay-only **body** <script>alert(1)</script>', str_repeat('1', 64), 1000)->toArray();
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($server, $error);
        $address = stream_socket_get_name($server, false);
        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid);
        if ($pid === 0) {
            try {
                for ($i = 0; $i < ($outcome === 'success' ? 2 : 1); ++$i) {
                    $socket = stream_socket_accept($server, 8);
                    if ($socket === false) { exit(2); }
                    stream_set_timeout($socket, 8);
                    $headers = '';
                    while (!str_contains($headers, "\r\n\r\n")) {
                        $part = fread($socket, 1);
                        if ($part === '' || $part === false) { exit(3); }
                        $headers .= $part;
                    }
                    if (!preg_match('/Sec-WebSocket-Key:\s*(.+)\r\n/i', $headers, $matches)) { exit(4); }
                    $accept = base64_encode(sha1(trim($matches[1]) . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
                    fwrite($socket, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: $accept\r\n\r\n");
                    $request = json_decode(self::readFrame($socket), true);
                    if (($request[0] ?? null) !== 'REQ') { exit(5); }
                    $subscription = $request[1];
                    if ($outcome === 'auth') {
                        self::writeFrame($socket, ['AUTH', 'test-challenge']);
                    } elseif ($outcome === 'closed') {
                        self::writeFrame($socket, ['CLOSED', $subscription, 'restricted: denied']);
                    } elseif ($outcome === 'timeout') {
                        sleep(5);
                    } else {
                        self::writeFrame($socket, ['EVENT', $subscription, $event]);
                        self::writeFrame($socket, ['EOSE', $subscription]);
                    }
                    usleep(300000);
                    fclose($socket);
                }
                fclose($server);
                pcntl_exec('/bin/true');
                exit(7);
            } catch (\Throwable) {
                exit(6);
            }
        }
        fclose($server);

        $viewer = new User();
        $viewer->setNpub(PublicKey::fromHex(str_repeat('a', 64))->toBech32());
        $viewer->setRoles([RolesEnum::ESSAYIST_MEMBER->value]);
        $mutes = $this->createMock(UserMuteListService::class);
        $mutes->method('getMutedPubkeysStrict')->willReturn([]);
        $authors = $this->createMock(ContentAuthorAccessPolicy::class);
        $authors->method('suppressedPubkeys')->willReturn([]);
        $cache = $this->createMock(RedisCacheService::class);
        $cache->method('getMultipleMetadata')->willReturn([]);
        $service = new EssayistFeedService(
            'ws://' . $address, new InnisNostrClientFactory(new NullLogger()),
            $this->createMock(EventRepository::class), $mutes, $authors, $cache,
            new NostrEventVerifier($signer), new NullLogger(),
        );
        try {
            if ($outcome === 'success') {
                $cards = $service->latest($viewer)['articles'];
                self::assertCount(1, $cards);
                self::assertSame($event['id'], $cards[0]->id);
                $routes = new RouteCollection();
                $routes->add('app_essayist_read', new Route('/essayist/read/{eventId}', requirements: ['eventId' => '[0-9a-f]{64}']));
                $context = new RequestContext();
                $router = new UrlGenerator($routes, $context);
                $twig = new Environment(new ChainLoader([
                    new ArrayLoader(['layout.html.twig' => '{% block title %}{% endblock %}{% block body %}{% endblock %}']),
                    new FilesystemLoader(__DIR__ . '/../../../../templates'),
                ]), ['strict_variables' => true]);
                $twig->addGlobal('app', (object) ['user' => null]);
                $twig->addGlobal('brand_name', 'Newsroom');
                $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));
                $twig->addFunction(new TwigFunction('path', static fn (string $name, array $parameters = []): string => $name === 'app_essayist_read' ? $router->generate($name, $parameters) : '/other'));
                $twig->addFunction(new TwigFunction('ux_icon', static fn (): string => ''));
                $html = $twig->render('essayist/_article_card.html.twig', ['article' => $cards[0], 'authorsMetadata' => []]);
                foreach (['foryou', 'follows', 'topics'] as $tab) {
                    $tabHtml = $twig->render('essayist/tabs/_' . $tab . '.html.twig', [
                        'articles' => $cards, 'authorsMetadata' => [], 'isLoggedIn' => true,
                        'followCount' => 1, 'interestTags' => ['topic'], 'sourceLabels' => [],
                    ]);
                    self::assertStringContainsString('/essayist/read/' . $event['id'], $tabHtml);
                }
                $feedHtml = $twig->render('essayist/feed.html.twig', [
                    'articles' => $cards, 'authorsMetadata' => [], 'isAdmin' => false,
                ]);
                self::assertStringContainsString('/essayist/read/' . $event['id'], $feedHtml);
                self::assertMatchesRegularExpression('/href="([^"]+)"/', $html);
                preg_match('/href="([^"]+)"/', $html, $matches);
                $matched = (new UrlMatcher($routes, $context))->match($matches[1]);
                self::assertSame('app_essayist_read', $matched['_route']);
                self::assertSame($event['id'], $matched['eventId']);

                $container = new Container();
                $storage = new TokenStorage();
                $storage->setToken(new UsernamePasswordToken($viewer, 'main', $viewer->getRoles()));
                $container->set('security.token_storage', $storage);
                $container->set('twig', $twig);
                $controller = new EssayistArticleController();
                $controller->setContainer($container);
                $converter = new Converter($cache, $twig, new ArticleFactory(), new \AsciiDocConverter(), $this->createMock(EventRepository::class));
                $local = $this->createMock(ArticleRepository::class);
                $local->method('findOneBy')->willReturn(null);
                $response = $controller->read($matched['eventId'], $service, $local, $converter, new NullLogger());
                self::assertSame(200, $response->getStatusCode());
                self::assertStringContainsString('Relay revision', $response->getContent());
                self::assertStringContainsString('<strong>body</strong>', $response->getContent());
                self::assertStringNotContainsString('<script>alert(1)</script>', $response->getContent());
                self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
            } else {
                try {
                    $service->latest($viewer);
                    self::fail('Relay failure must not look like an empty feed');
                } catch (\RuntimeException $exception) {
                    self::assertStringContainsString(match ($outcome) {
                        'auth' => 'authentication', 'closed' => 'restricted: denied', default => 'timed out',
                    }, $exception->getMessage());
                }
            }
        } finally {
            pcntl_waitpid($pid, $status);
            self::assertSame(0, pcntl_wexitstatus($status));
        }
    }

    public function relayOutcomes(): array
    {
        return [['auth'], ['closed'], ['timeout'], ['success']];
    }

    private static function readFrame($socket): string
    {
        $head = self::readBytes($socket, 2);
        $length = ord($head[1]) & 127;
        if ($length === 126) { $length = unpack('n', self::readBytes($socket, 2))[1]; }
        if ($length === 127) { $length = unpack('J', self::readBytes($socket, 8))[1]; }
        $mask = (ord($head[1]) & 128) ? self::readBytes($socket, 4) : '';
        $payload = self::readBytes($socket, $length);
        if ($mask !== '') {
            for ($i = 0; $i < $length; ++$i) { $payload[$i] = $payload[$i] ^ $mask[$i % 4]; }
        }
        return $payload;
    }

    private static function readBytes($socket, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = fread($socket, $length - strlen($data));
            if ($chunk === '' || $chunk === false) { throw new \RuntimeException('Socket closed'); }
            $data .= $chunk;
        }
        return $data;
    }

    private static function writeFrame($socket, array $message): void
    {
        $data = json_encode($message, JSON_THROW_ON_ERROR);
        $size = strlen($data);
        fwrite($socket, chr(0x81) . ($size < 126 ? chr($size) : chr(126) . pack('n', $size)) . $data);
    }
}
