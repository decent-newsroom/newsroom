<?php

declare(strict_types=1);

namespace App\Service\Commerce;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Versioned authenticated encryption with an operator-provided 32-byte key. */
final readonly class NwcCredentialCipher
{
    public function __construct(#[Autowire('%env(default::NWC_CREDENTIAL_KEY)%')] private ?string $encodedKey = null) {}

    public function encrypt(string $uri): string
    {
        $key = $this->key();
        try {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($uri, $nonce, $key));
        } finally {
            sodium_memzero($key);
        }
    }

    public function decrypt(string $ciphertext): string
    {
        $key = $this->key();
        try {
            if (!str_starts_with($ciphertext, 'v1:') || ($data = base64_decode(substr($ciphertext, 3), true)) === false || strlen($data) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
                throw new NwcException('Invalid encrypted wallet credentials.');
            }
            $plain = sodium_crypto_secretbox_open(substr($data, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($data, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
            if ($plain === false) {
                throw new NwcException('Unable to decrypt wallet credentials.');
            }
            return $plain;
        } finally {
            sodium_memzero($key);
        }
    }

    private function key(): string
    {
        $key = base64_decode($this->encodedKey ?? '', true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new NwcException('NWC_CREDENTIAL_KEY must be a base64-encoded 32-byte key.');
        }
        return $key;
    }
}
