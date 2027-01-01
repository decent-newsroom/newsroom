<?php

declare(strict_types=1);

namespace App\Security;

use App\Service\Nostr\NostrEventVerifier;
use Symfony\Component\HttpFoundation\Request;

/** Verifies the signed request; callers must additionally prevent event replay. */
final readonly class Nip98RequestVerifier
{
    public function __construct(private NostrEventVerifier $events) {}

    /** @return array{pubkey: string, event_id: string} */
    public function verify(Request $request): array
    {
        $header = $request->headers->get('Authorization', '');
        if (!str_starts_with($header, 'Nostr ') || strlen($header) > 16384) {
            throw new \InvalidArgumentException('Invalid authorization.');
        }

        try {
            $json = base64_decode(substr($header, 6), true);
            $data = $json === false ? null : json_decode($json, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($data) || !isset($data['kind'], $data['created_at'], $data['tags'], $data['id'], $data['sig'], $data['pubkey'])
                || !is_int($data['kind']) || $data['kind'] !== 27235 || !is_int($data['created_at'])
                || abs(time() - $data['created_at']) > 60 || !is_array($data['tags'])) {
                throw new \InvalidArgumentException('Invalid authorization event.');
            }
            $event = $this->events->fromArray($data);
            if (!$this->events->verify($event)) {
                throw new \InvalidArgumentException('Invalid authorization signature.');
            }
            $values = [];
            foreach ($data['tags'] as $tag) {
                if (!is_array($tag) || !isset($tag[0], $tag[1]) || !is_string($tag[0]) || !is_string($tag[1])) {
                    throw new \InvalidArgumentException('Invalid authorization tag.');
                }
                if (in_array($tag[0], ['u', 'method', 'payload'], true)) {
                    if (isset($values[$tag[0]])) {
                        throw new \InvalidArgumentException('Duplicate authorization tag.');
                    }
                    $values[$tag[0]] = $tag[1];
                }
            }
            if (($values['u'] ?? null) !== $request->getSchemeAndHttpHost() . $request->getRequestUri()
                || ($values['method'] ?? null) !== $request->getMethod()) {
                throw new \InvalidArgumentException('Authorization does not match request.');
            }
            $body = $request->getContent();
            if (($body !== '' || isset($values['payload'])) && !hash_equals(hash('sha256', $body), $values['payload'] ?? '')) {
                throw new \InvalidArgumentException('Authorization does not match request body.');
            }
            return ['pubkey' => $event->getPubkey()->toHex(), 'event_id' => $event->getId()->toHex()];
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('Invalid NIP-98 authorization.', 0, $e);
        }
    }
}
