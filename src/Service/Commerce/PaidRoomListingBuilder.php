<?php

declare(strict_types=1);

namespace App\Service\Commerce;

/** Builds the public portion of a room listing for the owner's Nostr signer. */
final class PaidRoomListingBuilder
{
    /** @return array{kind: int, content: string, tags: list<list<string>>} */
    public function build(string $identifier, string $title, string $description, int $priceSats, string $checkoutUrl, ?string $publicCordnReference = null): array
    {
        if (trim($identifier) === '' || trim($title) === '' || $priceSats < 0
            || ($priceSats === 0 && ($publicCordnReference === null || trim($publicCordnReference) === ''))
            || ($priceSats > 0 && $publicCordnReference !== null)
            || ($publicCordnReference !== null && (stripos($publicCordnReference, 'nostr+walletconnect:') !== false
                || stripos($publicCordnReference, 'nostrwalletconnect:') !== false))) {
            throw new \InvalidArgumentException('Invalid listing identifier, title, price or public reference.');
        }

        $url = parse_url($checkoutUrl);
        if ($url === false || ($url['scheme'] ?? '') !== 'https' || empty($url['host']) || isset($url['user']) || isset($url['pass']) || isset($url['fragment'])) {
            throw new \InvalidArgumentException('The checkout URL must be an HTTPS URL without credentials or a fragment.');
        }

        // Integer arithmetic preserves all eight decimal places, including one sat.
        $whole = intdiv($priceSats, 100_000_000);
        $fraction = rtrim(str_pad((string) ($priceSats % 100_000_000), 8, '0', STR_PAD_LEFT), '0');
        $price = (string) $whole . ($fraction === '' ? '' : '.' . $fraction);

        $tags = [
            ['d', $identifier],
            ['title', $title],
            ['price', $price, 'BTC'],
            ['t', 'bookclub'],
            ['t', 'cordn'],
            ['status', 'active'],
            ['checkout', $checkoutUrl],
        ];
        if ($publicCordnReference !== null) {
            $tags[] = ['cordn', $publicCordnReference];
        }

        return [
            'kind' => 30402,
            'content' => $description,
            'tags' => $tags,
        ];
    }
}
