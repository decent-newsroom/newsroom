<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;

/** Authenticates each request and consumes its event ID across all app replicas. */
final readonly class Nip98RequestAuthenticator
{
    public function __construct(private Nip98RequestVerifier $verifier, private \Redis $redis) {}

    public function authenticate(Request $request): string
    {
        $identity = $this->verifier->verify($request);
        // A future-dated event can remain valid for almost 120 seconds.
        // Redis SET NX is atomic; a failed connection must never authenticate.
        $stored = $this->redis->set('nip98:admissions:' . $identity['event_id'], '1', ['nx', 'ex' => 125]);
        if ($stored !== true) {
            throw new \InvalidArgumentException('Authorization event has already been used.');
        }

        return $identity['pubkey'];
    }
}
