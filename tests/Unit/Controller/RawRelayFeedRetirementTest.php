<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Command\RunWorkersCommand;
use App\Controller\EssayistController;
use App\Entity\User;
use App\Enum\RolesEnum;
use App\Repository\FollowPackSourceRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\FollowPackService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Yaml\Yaml;

final class RawRelayFeedRetirementTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    public function testRetiredRoutesAndCodeAreGoneWhileEssayistRoutesRemain(): void
    {
        self::assertFalse(class_exists('App\\Controller\\Reader\\RelayFeedController'));
        self::assertFalse(class_exists('App\\Service\\Nostr\\RelayFeedBufferService'));
        self::assertFalse(method_exists(EssayistController::class, 'homeKeepalive'));
        self::assertFalse(method_exists(EssayistController::class, 'sidebarLatest'));

        foreach (['home' => '/home', 'feed' => '/feed', 'homeFeedTab' => '/home/tab/{tab}'] as $method => $path) {
            $attributes = (new \ReflectionMethod(EssayistController::class, $method))->getAttributes(Route::class);
            self::assertCount(1, $attributes);
            self::assertSame($path, $attributes[0]->newInstance()->path);
        }
    }

    public function testMemberHomeRendersWithoutLiveStreamDependencies(): void
    {
        $controller = $this->getMockBuilder(EssayistController::class)
            ->onlyMethods(['getUser', 'render'])
            ->getMock();
        $controller->method('getUser')->willReturn((new User())->setRoles([RolesEnum::ESSAYIST_MEMBER->value]));
        $controller->expects(self::once())->method('render')->with(
            'essayist/home.html.twig',
            self::callback(static fn (array $data): bool => !array_key_exists('mercure_topic', $data)),
        )->willReturn(new Response('home'));
        $repo = $this->createMock(FollowPackSourceRepository::class);
        $repo->expects(self::once())->method('findByPurpose')->willReturn(null);

        $response = $controller->home(
            $repo,
            $this->createMock(FollowPackService::class),
            $this->createMock(RedisCacheService::class),
        );
        self::assertSame('home', $response->getContent());
    }

    public function testTransportAndWorkerKeepOnlyNormalConsumers(): void
    {
        $config = Yaml::parseFile(self::ROOT . '/config/packages/messenger.yaml')['framework']['messenger'];
        self::assertSame(['async', 'async_low_priority', 'async_profiles'], array_keys($config['transports']));
        self::assertArrayNotHasKey('App\\Message\\StartRelayFeedMessage', $config['routing']);
        self::assertSame('async', $config['routing']['App\\Message\\FetchAuthorArticlesMessage']);
        self::assertSame('async_low_priority', $config['routing']['App\\Message\\PersistGatewayEventsMessage']);

        $help = (new RunWorkersCommand())->getHelp();
        self::assertStringContainsString('async_low_priority', $help);
        self::assertStringNotContainsString('async_relay_feeds', $help);
        $source = file_get_contents(self::ROOT . '/src/Command/RunWorkersCommand.php');
        self::assertStringContainsString("'messenger:consume', 'async'", $source);
        self::assertStringContainsString("'messenger:consume', 'async_low_priority'", $source);
        self::assertStringNotContainsString('async_relay_feeds', $source);
    }

    public function testSidebarUsesSnapshotWithoutStreamAssets(): void
    {
        $home = file_get_contents(self::ROOT . '/templates/essayist/home.html.twig');
        $sidebar = file_get_contents(self::ROOT . '/templates/components/Atoms/LatestEssayistArticles.html.twig');
        self::assertStringContainsString('LatestEssayistArticles', $home);
        self::assertStringNotContainsString('content--essayist-latest', $home . $sidebar);
        self::assertStringNotContainsString('mercure_topic', $home);
        self::assertFileDoesNotExist(self::ROOT . '/assets/controllers/content/essayist_latest_controller.js');
        self::assertFileDoesNotExist(self::ROOT . '/assets/controllers/content/relay_feed_controller.js');
        self::assertStringNotContainsString('relay-feed.css', file_get_contents(self::ROOT . '/assets/app.js'));
    }

    public function testLocalesAndChapterFallbackDoNotDependOnRetiredKeys(): void
    {
        foreach (['en', 'de', 'es', 'fr', 'it', 'sl'] as $locale) {
            $translations = Yaml::parseFile(self::ROOT . '/translations/messages.' . $locale . '.yaml');
            self::assertArrayNotHasKey('relay_feed', $translations);
            self::assertArrayNotHasKey('relayFeeds', $translations['nav']);
            self::assertNotEmpty($translations['event_workspace']['preview']['untitled']);
        }

        $chapter = file_get_contents(self::ROOT . '/templates/chapter/_parent_frame.html.twig');
        self::assertStringContainsString('event_workspace.preview.untitled', $chapter);
        self::assertStringNotContainsString('relay_feed.', $chapter);
    }
}
