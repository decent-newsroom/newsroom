<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Publishing;

use App\Entity\User;
use App\Service\Publishing\EditorArticleAuthorizer;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use PHPUnit\Framework\TestCase;

final class EditorArticleAuthorizerTest extends TestCase
{
    public function testOnlyAuthenticatedAuthorCanSubmitArticleOrDraft(): void
    {
        $author = str_repeat('a', 64);
        $user = new User();
        $user->setNpub(PublicKey::fromHex($author)->toBech32());
        $policy = new EditorArticleAuthorizer();

        self::assertTrue($policy->isAuthorized($user, ['kind' => 30023, 'pubkey' => $author]));
        self::assertTrue($policy->isAuthorized($user, ['kind' => 30024, 'pubkey' => $author]));
        self::assertFalse($policy->isAuthorized(null, ['kind' => 30023, 'pubkey' => $author]));
        self::assertFalse($policy->isAuthorized($user, ['kind' => 30023, 'pubkey' => str_repeat('b', 64)]));
        self::assertFalse($policy->isAuthorized($user, ['kind' => 7, 'pubkey' => $author]));
        self::assertFalse($policy->isAuthorized($user, ['kind' => '30023', 'pubkey' => $author]));
    }

    public function testMissingOrInvalidIdentityFailsClosed(): void
    {
        $user = new User();
        $policy = new EditorArticleAuthorizer();
        $event = ['kind' => 30023, 'pubkey' => str_repeat('a', 64)];
        self::assertFalse($policy->isAuthorized($user, $event));
        $user->setNpub('invalid');
        self::assertFalse($policy->isAuthorized($user, $event));
        self::assertFalse($policy->isAuthorized($user, ['kind' => 30023, 'pubkey' => []]));
    }
}
