<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Essayist;

use App\Controller\Administration\EssayistAdminController;
use App\Controller\Api\EssayistWriterPolicyController;
use App\Dto\UserMetadata;
use App\Entity\EssayistMembership;
use App\Entity\EssayistZapClaim;
use App\Entity\User;
use App\Enum\RolesEnum;
use App\Repository\UserEntityRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Essayist\EssayistMembershipCacheService;
use App\Service\LNURLResolver;
use App\Service\Nostr\NostrSigner;
use App\Service\QRGenerator;
use App\Twig\Components\Molecules\ZapButton;
use Doctrine\ORM\EntityManagerInterface;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

final class EssayistPaymentRetirementTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../..';
    private const PUBKEY = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public function testPaymentServicesCommandsAndCronAreRetiredButHistoricalEntitiesRemain(): void
    {
        foreach ([
            'App\\Service\\Essayist\\EssayistMembershipService',
            'App\\Service\\Essayist\\EssayistZapClaimService',
            'App\\Controller\\Api\\Essayist\\EssayistZapClaimController',
            'App\\Twig\\Components\\Molecules\\EssayistClaimZapButton',
            'App\\Command\\EssayistZapReceiptWorkerCommand',
            'App\\Command\\EssayistReviewZapClaimsCommand',
            'App\\Command\\EssayistExpireMembershipsCommand',
        ] as $class) {
            self::assertFalse(class_exists($class), $class);
        }

        self::assertTrue(class_exists(EssayistMembership::class));
        self::assertTrue(class_exists(EssayistZapClaim::class));
        $cron = file_get_contents(self::ROOT . '/docker/cron/crontab');
        self::assertStringNotContainsString('essayist:check-zap-receipts', $cron);
        self::assertStringNotContainsString('essayist:expire-memberships', $cron);
        self::assertStringContainsString('updates-pro:check-receipts', $cron);
        self::assertStringContainsString('vanity:check-receipts', $cron);
    }

    public function testAdminApprovalAndRevokeUpdateRoleAndGatewayCacheWithoutPayment(): void
    {
        $npub = PublicKey::fromHex(self::PUBKEY)->toBech32();
        $user = new User();
        $user->setNpub($npub);
        $user->setRoles([RolesEnum::ESSAYIST_CANDIDATE->value, 'ROLE_EDITOR']);
        $users = $this->createMock(UserEntityRepository::class);
        $users->method('find')->with(123)->willReturn($user);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::exactly(2))->method('flush');
        $redis = $this->createMock(\Redis::class);
        $redis->expects(self::once())->method('setex')->with('essayist_member:' . self::PUBKEY, 600, '1');
        $redis->expects(self::once())->method('del')->with('essayist_member:' . self::PUBKEY);
        $redis->expects(self::once())->method('publish')->with('essayist_member_revoked', self::PUBKEY);
        $controller = $this->getMockBuilder(EssayistAdminController::class)
            ->setConstructorArgs([new EssayistMembershipCacheService($redis, new NullLogger())])
            ->onlyMethods(['addFlash', 'redirectToRoute'])
            ->getMock();
        $controller->method('redirectToRoute')->willReturn(new RedirectResponse('/admin/essayist'));

        $controller->approveCandidate(123, $users, $em);
        self::assertContains(RolesEnum::ESSAYIST_MEMBER->value, $user->getRoles());
        self::assertNotContains(RolesEnum::ESSAYIST_CANDIDATE->value, $user->getRoles());
        self::assertContains('ROLE_EDITOR', $user->getRoles());

        $policy = new EssayistWriterPolicyController($users, 'test-secret');
        $users->method('findOneBy')->willReturn($user);
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer test-secret']);
        self::assertTrue(json_decode($policy->check(self::PUBKEY, $request)->getContent(), true)['approved']);

        $controller->revokeMember(123, $users, $em);
        self::assertNotContains(RolesEnum::ESSAYIST_MEMBER->value, $user->getRoles());
        self::assertContains('ROLE_EDITOR', $user->getRoles());
        self::assertFalse(json_decode($policy->check(self::PUBKEY, $request)->getContent(), true)['approved']);
    }

    public function testOrdinaryZapInvoiceAndCloseRemainIndependentOfMembership(): void
    {
        $lnurl = $this->createMock(LNURLResolver::class);
        $lnurl->expects(self::once())->method('resolve')->with('writer@example.com', null)->willReturn((object) [
            'minSendable' => 1000,
            'maxSendable' => 1000000,
            'allowsNostr' => true,
            'nostrPubkey' => self::PUBKEY,
            'bech32' => null,
            'callback' => 'https://example.com/callback',
        ]);
        $lnurl->expects(self::once())->method('requestInvoice')
            ->with('https://example.com/callback', 21000, 'signed-request', null)->willReturn('invoice');
        $signer = $this->createMock(NostrSigner::class);
        $signer->expects(self::once())->method('buildZapRequest')
            ->with(self::PUBKEY, 21000, 'writer@example.com', '', ['wss://relay.example'], [])
            ->willReturn('signed-request');
        $qr = $this->createMock(QRGenerator::class);
        $qr->expects(self::once())->method('svg')->with('lightning:INVOICE', 280)->willReturn('<svg/>');
        $button = new ZapButton($lnurl, $signer, $qr, new NullLogger(), $this->createMock(RedisCacheService::class), ['wss://relay.example']);
        $button->recipientPubkey = self::PUBKEY;
        $button->recipientLud16 = 'writer@example.com';
        $button->openDialog();
        $button->createInvoice();
        self::assertSame('invoice', $button->phase);
        self::assertSame('invoice', $button->bolt11);
        self::assertSame('<svg/>', $button->qrSvg);

        $button->closeDialog();
        self::assertFalse($button->open);
        self::assertSame('idle', $button->phase);
        self::assertSame('', $button->bolt11);
        self::assertFalse(method_exists($button, 'discardPendingClaim'));
        self::assertFalse(property_exists($button, 'enableMembershipClaim'));
    }

    public function testZapSplitInvoiceStillUsesRecipientMetadata(): void
    {
        $cache = $this->createMock(RedisCacheService::class);
        $cache->expects(self::once())->method('getMetadata')->with(self::PUBKEY)
            ->willReturn(new UserMetadata(lud16: ['writer@example.com']));
        $lnurl = $this->createMock(LNURLResolver::class);
        $lnurl->method('resolve')->with('writer@example.com', null)->willReturn((object) [
            'minSendable' => 1000,
            'maxSendable' => 1000000,
            'allowsNostr' => true,
            'bech32' => null,
            'callback' => 'https://example.com/callback',
        ]);
        $lnurl->expects(self::once())->method('requestInvoice')
            ->with('https://example.com/callback', 21000, 'signed-request', null)->willReturn('invoice');
        $signer = $this->createMock(NostrSigner::class);
        $signer->method('buildZapRequest')->willReturn('signed-request');
        $qr = $this->createMock(QRGenerator::class);
        $qr->method('svg')->willReturn('<svg/>');
        $button = new ZapButton($lnurl, $signer, $qr, new NullLogger(), $cache);
        $button->recipientLud16 = 'writer@example.com';
        $button->zapSplits = [['recipient' => self::PUBKEY, 'weight' => 1]];

        $button->openDialog();
        $button->createInvoice();
        self::assertSame('invoice', $button->phase);
        self::assertSame('invoice', $button->invoices[0]['bolt11']);
        $button->markAsPaid();
        self::assertTrue($button->invoices[0]['paid']);
        $button->closeDialog();
        self::assertSame([], $button->invoices);
    }
}
