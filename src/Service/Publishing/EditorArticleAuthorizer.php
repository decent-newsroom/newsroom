<?php

declare(strict_types=1);

namespace App\Service\Publishing;

use App\Entity\User;
use App\Enum\KindsEnum;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;

final class EditorArticleAuthorizer
{
    /** @param array<string, mixed> $event */
    public function isAuthorized(?User $user, array $event): bool
    {
        if ($user === null || $user->getNpub() === null
            || !in_array($event['kind'] ?? null, [KindsEnum::LONGFORM->value, KindsEnum::LONGFORM_DRAFT->value], true)
            || !is_string($event['pubkey'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $event['pubkey']) !== 1) {
            return false;
        }

        $npub = strtolower(trim($user->getNpub()));
        if (str_starts_with($npub, 'nostr:')) {
            $npub = substr($npub, 6);
        }

        try {
            $key = PublicKey::fromBech32($npub);
            return $key !== null && hash_equals($key->toHex(), $event['pubkey']);
        } catch (\Throwable) {
            return false;
        }
    }
}
