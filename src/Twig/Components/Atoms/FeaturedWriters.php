<?php

namespace App\Twig\Components\Atoms;

use App\Repository\UserEntityRepository;
use App\Service\Cache\RedisCacheService;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

#[AsTwigComponent]
final class FeaturedWriters
{
    public array $writers = [];

    public function __construct(
        private readonly RedisCacheService $redisCacheService,
        private readonly UserEntityRepository $userRepository
    ) {}

    public function mount(): void
    {
        // Get top 3 featured writers ordered by most recent article
        $featuredUsers = $this->userRepository->findTopFeaturedWriters(3);

        if (empty($featuredUsers)) {
            return;
        }

        // Convert npubs to hex pubkeys for metadata lookup
        $hexPubkeys = [];
        $npubToHex = [];
        foreach ($featuredUsers as $user) {
            $npub = $user->getNpub();
            if (str_starts_with(strtolower(trim((string) ($npub))), 'npub1')) {
                $hex = (static function (string $npub): string { $npub = strtolower(trim($npub)); if (str_starts_with($npub, 'nostr:')) { $npub = substr($npub, 6); } return PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub'); })((string) ($npub));
                $hexPubkeys[] = $hex;
                $npubToHex[$npub] = $hex;
            }
        }

        if (empty($hexPubkeys)) {
            return;
        }

        // Batch fetch metadata for all featured writers
        $metadataMap = $this->redisCacheService->getMultipleMetadata($hexPubkeys, refreshOnMiss: false);

        // Build writers array with npub and metadata
        foreach ($featuredUsers as $user) {
            $npub = $user->getNpub();
            $hex = $npubToHex[$npub] ?? null;
            if ($hex && isset($metadataMap[$hex])) {
                $this->writers[] = [
                    'npub' => $npub,
                    'pubkey' => $hex,
                    'metadata' => $metadataMap[$hex]->toStdClass(), // Convert to stdClass for template compatibility
                    'user' => $user,
                ];
            }
        }
    }
}
