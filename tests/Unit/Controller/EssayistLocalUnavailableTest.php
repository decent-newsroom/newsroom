<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\EssayistController;
use App\Entity\Event;
use App\Entity\User;
use App\Enum\RolesEnum;
use App\Service\Essayist\EssayistMemberActivityService;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\UserMuteListService;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

final class EssayistLocalUnavailableTest extends TestCase
{
    /** @dataProvider entitledRoles */
    public function testFeedReadsRelayForMembersAndAdmins(array $roles): void
    {
        $controller = $this->controller($roles);
        $feed = $this->createMock(\App\Service\Essayist\EssayistFeedService::class);
        $feed->expects(self::once())->method('latest')->willReturn(['articles' => [(object) ['title' => 'Relay']], 'authorsMetadata' => []]);
        $controller->expects(self::once())->method('render')->with(
            'essayist/feed.html.twig',
            self::callback(static fn (array $data): bool => !$data['feedUnavailable'] && count($data['articles']) === 1),
        )->willReturn(new Response('relay'));
        self::assertSame('relay', $controller->feed($feed, new NullLogger())->getContent());
    }

    public function entitledRoles(): array
    {
        return [
            'member' => [[RolesEnum::ESSAYIST_MEMBER->value]],
            'admin' => [['ROLE_ADMIN']],
        ];
    }

    public function testRelayFailureIsNotReportedAsAnEmptyFeed(): void
    {
        $controller = $this->controller([RolesEnum::ESSAYIST_MEMBER->value]);
        $feed = $this->createMock(\App\Service\Essayist\EssayistFeedService::class);
        $feed->method('latest')->willThrowException(new \RuntimeException('relay offline'));
        $controller->expects(self::once())->method('render')->with(
            'essayist/feed.html.twig',
            self::callback(static fn (array $data): bool => $data['feedUnavailable'] && $data['articles'] === []),
        )->willReturn(new Response('unavailable'));
        self::assertSame('unavailable', $controller->feed($feed, new NullLogger())->getContent());
    }

    /** @dataProvider deniedRoles */
    public function testFeedPreservesEntitlement(?array $roles, string $reason): void
    {
        $controller = $this->controller($roles);
        $controller->expects(self::never())->method('render');
        $controller->expects(self::once())->method('redirectToRoute')
            ->with('app_static_essayist', ['join_status' => $reason])
            ->willReturn(new RedirectResponse('/essayist'));
        $feed = $this->createMock(\App\Service\Essayist\EssayistFeedService::class);
        $feed->expects(self::never())->method('latest');
        self::assertInstanceOf(RedirectResponse::class, $controller->feed($feed, new NullLogger()));
    }

    public function deniedRoles(): array
    {
        return [
            'anonymous' => [null, 'login_required'],
            'candidate' => [[RolesEnum::ESSAYIST_CANDIDATE->value], 'access_denied'],
            'ordinary' => [[], 'access_denied'],
        ];
    }

    /** @dataProvider disabledTabs */
    public function testCuratedTabsReadRelay(string $tab, array $roles): void
    {
        $controller = $this->controller($roles);
        $controller->expects(self::once())->method('render')
            ->with('essayist/tabs/_' . $tab . '.html.twig')
            ->willReturn(new Response('relay'));
        $events = $this->createMock(\App\Repository\EventRepository::class);
        $events->expects(self::never())->method('findByFilter');
        $users = $this->createMock(\App\Repository\UserEntityRepository::class);
        $users->expects(self::never())->method('findByRoleWithQuery');
        $activity = new EssayistMemberActivityService(
            $users,
            $events,
            new \App\Service\Nostr\NostrLinkParser(new NullLogger()),
        );
        $mutes = $this->createMock(UserMuteListService::class);
        $mutes->expects(self::never())->method('getMutedPubkeysStrict');
        $access = $this->createMock(ContentAuthorAccessPolicy::class);
        $access->expects(self::never())->method('suppressedPubkeys');
        $feed = $this->createMock(\App\Service\Essayist\EssayistFeedService::class);
        $feed->expects(self::once())->method('tab')->with(self::isInstanceOf(User::class), $tab)->willReturn(['articles' => []]);
        self::assertSame('relay', $controller->homeFeedTab(
            $tab, $activity, $mutes, $access, new NullLogger(), $feed,
        )->getContent());
    }

    public function disabledTabs(): array
    {
        $cases = [];
        foreach (['foryou', 'follows', 'topics'] as $tab) {
            foreach ($this->entitledRoles() as $name => [$roles]) {
                $cases[$tab . '-' . $name] = [$tab, $roles];
            }
        }
        return $cases;
    }

    /** @dataProvider deniedRoles */
    public function testTabsPreserveEntitlementWithoutReadingActivity(?array $roles, string $reason): void
    {
        $controller = $this->controller($roles);
        $controller->expects(self::once())->method('render')->with(
            'essayist/tabs/_foryou.html.twig',
            self::callback(static fn (array $data): bool => $data['articles'] === []
                && ($reason === 'login_required' ? !$data['isLoggedIn'] : $data['accessDenied'])),
        )->willReturn(new Response());
        $events = $this->createMock(\App\Repository\EventRepository::class);
        $events->expects(self::never())->method('findByFilter');
        $users = $this->createMock(\App\Repository\UserEntityRepository::class);
        $users->expects(self::never())->method('findByRoleWithQuery');
        $activity = new EssayistMemberActivityService(
            $users, $events, new \App\Service\Nostr\NostrLinkParser(new NullLogger()),
        );
        $controller->homeFeedTab(
            'activity', $activity, $this->createMock(UserMuteListService::class),
            $this->createMock(ContentAuthorAccessPolicy::class), new NullLogger(), $this->createMock(\App\Service\Essayist\EssayistFeedService::class),
        );
    }

    public function testActivityIsLocalAndSuppressesMutedAndBannedAuthors(): void
    {
        $viewer = str_repeat('a', 64);
        $muted = str_repeat('b', 64);
        $banned = str_repeat('c', 64);
        $controller = $this->controller([RolesEnum::ESSAYIST_MEMBER->value]);
        $events = $this->createMock(\App\Repository\EventRepository::class);
        $events->expects(self::once())->method('findByFilter')->willReturn([
            $this->event($muted), $this->event($viewer), $this->event($banned),
        ]);
        $users = $this->createMock(\App\Repository\UserEntityRepository::class);
        $member = new User();
        $member->setNpub(PublicKey::fromHex($viewer)->toBech32());
        $users->method('findByRoleWithQuery')->willReturn([$member]);
        $activity = new EssayistMemberActivityService(
            $users, $events, new \App\Service\Nostr\NostrLinkParser(new NullLogger()),
        );
        $mutes = $this->createMock(UserMuteListService::class);
        $mutes->expects(self::once())->method('getMutedPubkeysStrict')->with($viewer)->willReturn([$muted]);
        $access = $this->createMock(ContentAuthorAccessPolicy::class);
        $access->expects(self::once())->method('suppressedPubkeys')->willReturn([$banned]);
        $controller->expects(self::once())->method('render')->with(
            'essayist/tabs/_activity.html.twig',
            self::callback(static fn (array $data): bool => count($data['activity']) === 1
                && $data['activity'][0]['event']->getPubkey() === $viewer),
        )->willReturn(new Response('local'));
        self::assertSame('local', $controller->homeFeedTab(
            'activity', $activity, $mutes, $access, new NullLogger(), $this->createMock(\App\Service\Essayist\EssayistFeedService::class),
        )->getContent());
    }

    public function testActivityTemplateCannotTriggerNestedFetchOrUnescapeContent(): void
    {
        $template = file_get_contents(__DIR__ . '/../../../templates/essayist/tabs/_activity.html.twig');
        self::assertStringNotContainsString('include ', $template);
        self::assertStringNotContainsString('<twig:', $template);
        self::assertStringNotContainsString('|raw', $template);
        self::assertStringContainsString('{{ item.event.content }}', $template);
    }

    public function testHomeFeaturedWritersUseOnlyLocalPackAndCachedMetadata(): void
    {
        $author = str_repeat('b', 64);
        $controller = $this->controller([RolesEnum::ESSAYIST_MEMBER->value]);
        $packs = $this->createMock(\App\Repository\FollowPackSourceRepository::class);
        $packs->method('findByPurpose')->willReturn(
            (new \App\Entity\FollowPackSource())->setCoordinate('39089:' . $author . ':writers'),
        );
        $members = $this->createMock(\App\Service\FollowPackService::class);
        $members->expects(self::once())->method('getPubkeysFromCoordinate')->willReturn([$author]);
        $metadata = $this->createMock(\App\Service\Cache\RedisCacheService::class);
        $metadata->expects(self::once())->method('getMultipleMetadata')->with([$author], false)->willReturn([]);
        $controller->expects(self::once())->method('render')->with(
            'essayist/home.html.twig',
            self::callback(static fn (array $data): bool => count($data['featuredPackMembers']) === 1),
        )->willReturn(new Response('home'));
        self::assertSame('home', $controller->home($packs, $members, $metadata)->getContent());
    }

    public function testActivityPolicyFailureDoesNotFallBackToUnfilteredActivity(): void
    {
        $controller = $this->controller([RolesEnum::ESSAYIST_MEMBER->value]);
        $events = $this->createMock(\App\Repository\EventRepository::class);
        $events->expects(self::never())->method('findByFilter');
        $users = $this->createMock(\App\Repository\UserEntityRepository::class);
        $users->expects(self::never())->method('findByRoleWithQuery');
        $activity = new EssayistMemberActivityService(
            $users, $events, new \App\Service\Nostr\NostrLinkParser(new NullLogger()),
        );
        $mutes = $this->createMock(UserMuteListService::class);
        $mutes->method('getMutedPubkeysStrict')->willThrowException(new \RuntimeException('DB unavailable'));
        $controller->expects(self::once())->method('render')
            ->with('essayist/tabs/_unavailable.html.twig')->willReturn(new Response('unavailable'));
        self::assertSame('unavailable', $controller->homeFeedTab(
            'activity', $activity, $mutes,
            $this->createMock(ContentAuthorAccessPolicy::class), new NullLogger(), $this->createMock(\App\Service\Essayist\EssayistFeedService::class),
        )->getContent());
    }

    public function testControllerHasNoRelayClientOrImplicitMetadataRefresh(): void
    {
        $source = file_get_contents((new \ReflectionClass(EssayistController::class))->getFileName());
        self::assertStringNotContainsString('NostrClient', $source);
        self::assertStringNotContainsString('UserProfileService', $source);
        self::assertStringNotContainsString('->getFollows(', $source);
        self::assertStringContainsString('getMultipleMetadata($hexPubkeys, false)', $source);
        self::assertStringContainsString('getMultipleMetadata($pubkeys, false)', $source);
    }

    private function event(string $author): Event
    {
        $event = new Event();
        $event->setId(hash('sha256', $author));
        $event->setPubkey($author);
        $event->setKind(1111);
        $event->setContent('local');
        $event->setTags([]);
        $event->setCreatedAt(time());
        return $event;
    }

    private function controller(?array $roles): EssayistController
    {
        $controller = $this->getMockBuilder(EssayistController::class)
            ->onlyMethods(['getUser', 'render', 'redirectToRoute'])->getMock();
        $user = $roles === null ? null : (new User())->setRoles($roles);
        $user?->setNpub(PublicKey::fromHex(str_repeat('a', 64))->toBech32());
        $controller->method('getUser')->willReturn($user);
        return $controller;
    }
}
