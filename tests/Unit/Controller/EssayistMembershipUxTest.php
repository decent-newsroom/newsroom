<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\EssayistController;
use App\Entity\User;
use App\Enum\RolesEnum;
use App\Repository\EventRepository;
use App\Repository\UserEntityRepository;
use App\Service\Cache\RedisCacheService;
use Doctrine\ORM\EntityManagerInterface;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;

final class EssayistMembershipUxTest extends TestCase
{
    public function testRequestOnlyAddsCandidateAndPreservesHistoricalRoles(): void
    {
        $user = (new User())->setRoles([RolesEnum::ESSAYIST_EARLY_BIRD->value]);
        $controller = $this->controller($user);
        $controller->method('isCsrfTokenValid')->with('essayist_request_access', 'valid')->willReturn(true);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist')->with($user);
        $em->expects(self::once())->method('flush');
        $controller->expects(self::once())->method('redirectToRoute')
            ->with('app_static_essayist', ['join_status' => 'request_created'])
            ->willReturn(new RedirectResponse('/essayist'));

        $controller->requestAccess(new Request([], ['_token' => 'valid']), $em);

        self::assertContains(RolesEnum::ESSAYIST_CANDIDATE->value, $user->getRoles());
        self::assertContains(RolesEnum::ESSAYIST_EARLY_BIRD->value, $user->getRoles());
        self::assertNotContains(RolesEnum::ESSAYIST_MEMBER->value, $user->getRoles());
    }

    /** @dataProvider requestsNotCreated */
    public function testRequestIsNotCreatedForAnonymousInvalidMemberOrCandidate(?array $roles, bool $valid, string $status): void
    {
        $user = $roles === null ? null : (new User())->setRoles($roles);
        $controller = $this->controller($user);
        $controller->method('isCsrfTokenValid')->willReturn($valid);
        $controller->expects(self::once())->method('redirectToRoute')
            ->with('app_static_essayist', ['join_status' => $status])
            ->willReturn(new RedirectResponse('/essayist'));
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');
        $em->expects(self::never())->method('flush');
        $controller->requestAccess(new Request([], ['_token' => 'token']), $em);
    }

    public function requestsNotCreated(): array
    {
        return [
            'anonymous' => [null, true, 'login_required'],
            'invalid csrf' => [[], false, 'invalid_csrf'],
            'member' => [[RolesEnum::ESSAYIST_MEMBER->value], true, 'already_member'],
            'candidate' => [[RolesEnum::ESSAYIST_CANDIDATE->value], true, 'already_pending'],
        ];
    }

    /** @dataProvider directoryDenied */
    public function testDirectoryDeniesOtherUsers(?array $roles, string $status): void
    {
        $controller = $this->controller($roles === null ? null : (new User())->setRoles($roles));
        $controller->expects(self::once())->method('redirectToRoute')
            ->with('app_static_essayist', ['join_status' => $status])
            ->willReturn(new RedirectResponse('/essayist'));
        $users = $this->createMock(UserEntityRepository::class);
        $users->expects(self::never())->method('findByRoleWithQuery');
        $controller->members($users, $this->createMock(RedisCacheService::class), $this->createMock(EventRepository::class), new NullLogger());
    }

    public function directoryDenied(): array
    {
        return ['anonymous' => [null, 'login_required'], 'ordinary' => [[], 'access_denied']];
    }

    /** @dataProvider directoryAllowed */
    public function testDirectoryListsMembersWithAndWithoutLightningAddresses(array $roles): void
    {
        $viewer = (new User())->setRoles($roles);
        $viewer->setNpub($this->npub('a'));
        $without = new User();
        $without->setNpub($this->npub('b'));
        $with = (new User())->setLud16('writer@example.org');
        $with->setNpub($this->npub('c'));
        $controller = $this->controller($viewer);
        $users = $this->createMock(UserEntityRepository::class);
        $users->expects(self::once())->method('findByRoleWithQuery')
            ->with(RolesEnum::ESSAYIST_MEMBER->value, null, 500)->willReturn([$without, $with]);
        $cache = $this->createMock(RedisCacheService::class);
        $cache->method('getMultipleMetadata')->willReturn([]);
        $events = $this->createMock(EventRepository::class);
        $events->method('findLatestByPubkeyAndKind')->willReturn(null);
        $controller->expects(self::once())->method('render')->with(
            'essayist/members.html.twig',
            self::callback(static function (array $data) use ($without, $with): bool {
                $rows = array_column($data['members'], null, 'npub');
                return count($rows) === 2
                    && $rows[$without->getNpub()]['lud16'] === null
                    && $rows[$with->getNpub()]['lud16'] === 'writer@example.org';
            }),
        )->willReturn(new Response('directory'));
        self::assertSame('directory', $controller->members($users, $cache, $events, new NullLogger())->getContent());
    }

    public function directoryAllowed(): array
    {
        return [
            'candidate' => [[RolesEnum::ESSAYIST_CANDIDATE->value]],
            'member' => [[RolesEnum::ESSAYIST_MEMBER->value]],
            'admin' => [['ROLE_ADMIN']],
        ];
    }

    public function testDirectorySkipsInvalidIdentitiesAndNormalizesValidNpubs(): void
    {
        $viewer = (new User())->setRoles([RolesEnum::ESSAYIST_CANDIDATE->value]);
        $viewer->setNpub($this->npub('a'));
        $valid = new User();
        $valid->setNpub('  ' . strtoupper($this->npub('b')) . '  ');
        $members = [$valid];
        foreach ([null, '', 'not-an-npub', 'npub1invalid'] as $npub) {
            $invalid = new User();
            $invalid->setNpub($npub);
            $invalid->setLud16('writer@example.org');
            $members[] = $invalid;
        }

        $users = $this->createMock(UserEntityRepository::class);
        $users->method('findByRoleWithQuery')->willReturn($members);
        $cache = $this->createMock(RedisCacheService::class);
        $cache->expects(self::once())->method('getMultipleMetadata')
            ->with([str_repeat('b', 64)], false)->willReturn([]);
        $events = $this->createMock(EventRepository::class);
        $events->method('findLatestByPubkeyAndKind')->willReturn(null);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(4))->method('debug')
            ->with('Essayist members: skipping member with invalid npub', self::anything());
        $controller = $this->controller($viewer);
        $controller->expects(self::once())->method('render')->with(
            'essayist/members.html.twig',
            self::callback(fn (array $data): bool => count($data['members']) === 1
                && $data['members'][0]['npub'] === $this->npub('b')
                && $data['members'][0]['pubkey'] === str_repeat('b', 64)
                && $data['members'][0]['lud16'] === null),
        )->willReturn(new Response('directory'));
        self::assertSame('directory', $controller->members($users, $cache, $events, $logger)->getContent());
    }

    public function testRemovedPaymentAndEarlyBirdEndpointsAndControls(): void
    {
        self::assertFalse(method_exists(EssayistController::class, 'claimEarlyBird'));
        self::assertFalse(method_exists(EssayistController::class, 'attestClaim'));
        $template = file_get_contents(__DIR__ . '/../../../templates/essayist/members.html.twig');
        self::assertStringNotContainsString('EssayistClaimZapButton', $template);
        self::assertStringNotContainsString('enableMembershipClaim', $template);
        self::assertStringNotContainsString('claimsToAttest', $template);
        self::assertStringContainsString('if m.lud16 and m.pubkey and app.user.userIdentifier != m.npub', $template);
    }

    public function testPromoLinksToRequestAndTranslationsAreAvailableInEveryLocale(): void
    {
        $root = __DIR__ . '/../../..';
        $promo = file_get_contents($root . '/templates/components/Organisms/EssayistPromo.html.twig');
        self::assertStringContainsString('#essayist-join', $promo);
        self::assertStringNotContainsString('essayist-earlybird', $promo);
        foreach (['en', 'de', 'es', 'fr', 'it', 'sl'] as $locale) {
            $translations = Yaml::parseFile($root . '/translations/messages.' . $locale . '.yaml');
            $essayist = $translations['essayist'];
            self::assertNotEmpty($essayist['landing']['hero']['ctaAdmin']);
            self::assertNotEmpty($essayist['landing']['join']['status']['access_denied']);
            self::assertNotEmpty($essayist['members']['lede']);
            self::assertNotEmpty($essayist['promo']['cta']['launched']);
            self::assertSame($essayist['feed']['unavailable'], $translations['essayist.feed.unavailable']);
        }
    }

    private function controller(?User $user): EssayistController
    {
        $controller = $this->getMockBuilder(EssayistController::class)
            ->onlyMethods(['getUser', 'render', 'redirectToRoute', 'isCsrfTokenValid'])->getMock();
        $controller->method('getUser')->willReturn($user);
        return $controller;
    }

    private function npub(string $hex): string
    {
        return PublicKey::fromHex(str_repeat($hex, 64))->toBech32();
    }
}
