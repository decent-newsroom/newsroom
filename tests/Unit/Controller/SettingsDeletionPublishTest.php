<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\User\SettingsController;
use App\Entity\Event;
use App\Enum\KindsEnum;
use App\Service\GenericEventProjector;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\NostrEventIngressGuard;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrSigner;
use App\Service\Nostr\RelayPublishResult;
use App\Service\Nostr\UserProfileService;
use App\Service\Nostr\UserRelayListService;
use DecentNewsroom\NostrKernelBundle\Application\Event\ClassifyEventKind;
use DecentNewsroom\NostrKernelBundle\Application\Event\ValidateAndNormalizeEvent;
use DecentNewsroom\NostrKernelBundle\Infrastructure\Innis\InnisEventValidator;
use DecentNewsroom\NostrKernelBundle\Infrastructure\Innis\InnisSignatureVerifier;
use Innis\Nostr\Core\Domain\Service\EventValidationService;
use Innis\Nostr\Core\Domain\Service\NipComplianceValidator;
use Innis\Nostr\Core\Infrastructure\Adapter\Secp256k1SignatureAdapter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

final class SettingsDeletionPublishTest extends TestCase
{
    public function testSignedDeletionIsProjectedAndPublished(): void
    {
        $signatures = Secp256k1SignatureAdapter::create();
        $signer = new NostrSigner($signatures);
        $guard = new NostrEventIngressGuard(new ValidateAndNormalizeEvent(
            new InnisEventValidator(new EventValidationService($signatures, new NipComplianceValidator($signatures))),
            new ClassifyEventKind(),
            new InnisSignatureVerifier($signatures),
        ));
        $privateKey = str_repeat('1', 64);
        $article = $signer->signWithPrivateKey(KindsEnum::LONGFORM->value, [['d', 'article']], 'Article body', $privateKey)->toArray();
        $articleKind = (string) KindsEnum::LONGFORM->value;
        $event = $signer->signWithPrivateKey(
            KindsEnum::DELETION_REQUEST->value,
            [['e', $article['id']], ['a', $articleKind . ':' . $article['pubkey'] . ':article'], ['k', $articleKind]],
            'Delete request for “Article”',
            $privateKey,
        );
        $payload = $event->toArray();
        $request = Request::create('/api/settings/event/publish', 'POST', content: json_encode([
            'event' => $payload,
        ], JSON_THROW_ON_ERROR));

        $userProfiles = $this->createMock(UserProfileService::class);
        $userProfiles->expects(self::never())->method('persistUserEvent');
        $projector = $this->createMock(GenericEventProjector::class);
        $projector->expects(self::once())->method('projectEventFromNostrEvent')
            ->with((object) $payload, 'local')->willReturnCallback(static function (object $rawEvent) use ($guard): Event {
                $guard->normalizeObject($rawEvent);

                return new Event();
            });
        $relays = ['wss://relay.example'];
        $relayLists = $this->createMock(UserRelayListService::class);
        $relayLists->method('getRelaysForPublishing')->with($payload['pubkey'])->willReturn($relays);
        $client = $this->createMock(NostrClient::class);
        $client->expects(self::once())->method('publishEvent')
            ->with($event, $relays, 10)->willReturn([new RelayPublishResult(true)]);

        $controller = (new \ReflectionClass(SettingsController::class))->newInstanceWithoutConstructor();
        $response = $controller->publishEvent(
            $request, $client, $relayLists, new NostrEventVerifier($signer), $userProfiles, $projector, new NullLogger(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['success' => true, 'relays_success' => 1], json_decode($response->getContent(), true));
    }
}
