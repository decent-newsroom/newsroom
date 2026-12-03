<?php

namespace DecentNewsroom\UnfoldBundle\Config;

use DecentNewsroom\UnfoldBundle\Cache\StaleWhileRevalidateCache;
use DecentNewsroom\UnfoldBundle\Contract\EventReadGatewayInterface;
use DecentNewsroom\UnfoldBundle\Contract\LocalEventReadGatewayInterface;
use DecentNewsroom\UnfoldBundle\Contract\NostrEvent;
use DecentNewsroom\UnfoldBundle\Contract\PublicationSettingsStoreInterface;
use nostriphant\NIP19\Bech32;
use nostriphant\NIP19\Data\NAddr;
use Psr\Log\LoggerInterface;

/**
 * Normal rendering uses loadFromCoordinate() with local publication settings.
 * The load() AppData path is retained for legacy callers only:
 * 1. Fetching AppData event (kind 30078) via naddr
 * 2. Extracting magazineNaddr and theme from AppData
 * 3. Fetching root magazine event (kind 30040) via magazineNaddr
 * 4. Building SiteConfig from magazine event + theme
 *
 * Or directly from a magazine naddr (kind 30040) using loadFromMagazine()
 *
 * Page reads use cached or locally persisted data without refreshing the cache.
 * The explicit warmer refreshes entries outside the page-read path.
 */
class SiteConfigLoader
{
    private const FRESH_TTL = 120;   // 2 minutes - serve without revalidation
    private const STALE_TTL = 3600;  // 1 hour - serve stale while revalidating

    public function __construct(
        private readonly EventReadGatewayInterface $eventGateway,
        private readonly StaleWhileRevalidateCache $swrCache,
        private readonly LoggerInterface $logger,
        private readonly ?PublicationSettingsStoreInterface $settingsStore = null,
    ) {}

    /**
     * @deprecated Legacy compatibility only; setup uses local publication settings.
     * Load SiteConfig by AppData naddr string
     *
     * @param string $appDataNaddr naddr of the NIP-78 AppData event (kind 30078)
     * @throws \InvalidArgumentException if naddr is invalid
     */
    public function load(string $appDataNaddr): SiteConfig
    {
        $cacheKey = 'v4_site_config_' . md5($appDataNaddr);

        // Create a placeholder SiteConfig to use if fetch fails
        $placeholder = $this->createPlaceholderConfig($appDataNaddr, 'default');

        return $this->swrCache->read(
            $cacheKey,
            fn() => $this->fetchSiteConfigFromAppData($appDataNaddr),
            $placeholder // Return placeholder on failure
        );
    }

    /**
     * Fetch SiteConfig from AppData (internal fetcher for cache)
     */
    private function fetchSiteConfigFromAppData(string $appDataNaddr): SiteConfig
    {
        // 1. Load AppData event (kind 30078)
        $appData = $this->loadAppData($appDataNaddr);

        // 2. Load magazine event using magazineNaddr from AppData
        $magazineDecoded = $this->decodeNaddr($appData->magazineNaddr);
        $magazineEvent = $this->loadEvent($magazineDecoded);

        if ($magazineEvent === null) {
            throw new \RuntimeException(sprintf(
                'Could not fetch magazine event for naddr: %s',
                $appData->magazineNaddr
            ));
        }

        // 3. Build SiteConfig from magazine event + theme from AppData
        $siteConfig = SiteConfig::fromEvent($magazineEvent, $appData->magazineNaddr, $appData->theme);

        $this->logger->info('Loaded SiteConfig from AppData', [
            'appDataNaddr' => $appDataNaddr,
            'magazineNaddr' => $appData->magazineNaddr,
            'theme' => $appData->theme,
            'title' => $siteConfig->title,
            'categories' => count($siteConfig->categories),
        ]);

        return $siteConfig;
    }

    /**
     * Load SiteConfig directly from a magazine coordinate (kind:pubkey:identifier)
     * This is the preferred method - simpler than naddr
     *
     * @param string $coordinate Magazine coordinate (format: 30040:pubkey:slug)
     * @param string|null $theme Optional explicit override; otherwise local settings or default
     * @throws \InvalidArgumentException if coordinate is invalid or not kind 30040
     */
    public function loadFromCoordinate(string $coordinate, ?string $theme = null): SiteConfig
    {
        return $this->coordinateConfig($coordinate, $theme, false);
    }

    /** Refresh a publication cache synchronously, for explicit warming only. */
    public function warmFromCoordinate(string $coordinate): SiteConfig
    {
        return $this->coordinateConfig($coordinate, null, true);
    }

    private function coordinateConfig(string $coordinate, ?string $theme, bool $warm): SiteConfig
    {
        $coordinate = $this->normalizeCoordinate($coordinate);
        $settings = null;
        try {
            $settings = $this->settingsStore?->find($coordinate);
        } catch (\InvalidArgumentException $e) {
            // Existing malformed mappings retain the loader's placeholder behavior.
            $this->logger->warning('Invalid publication settings coordinate', ['coordinate' => $coordinate]);
        }
        $theme ??= $settings?->theme ?? 'default';
        $cacheKey = 'v4_site_config_coord_' . md5($coordinate);

        // Create a placeholder SiteConfig to use if fetch fails
        $placeholder = $this->createPlaceholderConfig($coordinate, $theme);

        $fetch = fn() => $this->fetchSiteConfigFromCoordinate($coordinate, 'default', $warm);
        $config = $warm
            ? $this->swrCache->refresh($cacheKey, $fetch, self::FRESH_TTL, self::STALE_TTL)
            : $this->swrCache->read($cacheKey, $fetch, $placeholder);

        // Apply local settings after the event cache, including warm and stale entries.
        if ($settings !== null) {
            $config = $config->withSettings($settings);
        }
        return $config->withTheme($theme);
    }

    /**
     * Fetch SiteConfig from coordinate (internal fetcher for cache)
     */
    private function fetchSiteConfigFromCoordinate(string $coordinate, string $theme, bool $warm = false): SiteConfig
    {
        $this->logger->info('Fetching SiteConfig from coordinate', [
            'coordinate' => $coordinate,
            'theme' => $theme,
        ]);

        try {
            // Parse coordinate: kind:pubkey:identifier
            $decoded = $this->parseCoordinate($coordinate);

            // Verify it's a kind 30040 event
            if ($decoded['kind'] !== 30040) {
                throw new \InvalidArgumentException(sprintf(
                    'Expected magazine event (kind %d), got kind %d',
                    30040,
                    $decoded['kind']
                ));
            }

            // Hosted rendering uses persisted events, including on a cache miss.
            $this->logger->info('Looking up magazine event through the host gateway', [
                'kind' => $decoded['kind'],
                'pubkey' => substr($decoded['pubkey'], 0, 8) . '...',
                'identifier' => $decoded['identifier'],
            ]);

            $magazineEvent = $this->loadEvent($decoded, $warm);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to parse coordinate or check database', [
                'coordinate' => $coordinate,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }

        if ($magazineEvent === null) {
            throw new \RuntimeException(sprintf(
                'Could not resolve magazine event for coordinate: %s',
                $coordinate
            ));
        }

        // Build SiteConfig directly from magazine event
        // Normalize coordinate: lowercase the pubkey portion to match graph storage
        $normalizedCoordinate = $this->normalizeCoordinate($coordinate);
        $siteConfig = SiteConfig::fromEvent($magazineEvent, $normalizedCoordinate, $theme);

        $this->logger->info('Loaded SiteConfig from coordinate', [
            'coordinate' => $coordinate,
            'theme' => $theme,
            'title' => $siteConfig->title,
            'categories' => count($siteConfig->categories),
        ]);

        return $siteConfig;
    }

    /**
     * Parse a coordinate string (kind:pubkey:identifier) into array
     * @throws \InvalidArgumentException if coordinate is invalid
     */
    private function parseCoordinate(string $coordinate): array
    {
        $parts = explode(':', $coordinate, 3);
        if (count($parts) !== 3) {
            throw new \InvalidArgumentException(sprintf(
                'Invalid coordinate format: %s (expected kind:pubkey:identifier)',
                $coordinate
            ));
        }

        return [
            'kind' => (int) $parts[0],
            'pubkey' => strtolower($parts[1]),
            'identifier' => $parts[2],
            'relays' => [],
        ];
    }

    /**
     * Normalize a coordinate string by lowercasing the pubkey portion.
     * Ensures consistency with graph storage (current_record.coord).
     */
    private function normalizeCoordinate(string $coordinate): string
    {
        $parts = explode(':', $coordinate, 3);
        if (count($parts) >= 2) {
            $parts[1] = strtolower($parts[1]);
        }
        return implode(':', $parts);
    }

    /**
     * @deprecated Use loadFromCoordinate() instead
     * Load SiteConfig directly from a magazine naddr (kind 30040)
     * This bypasses the AppData layer and uses a default theme
     *
     * @param string $magazineNaddr naddr of the magazine event (kind 30040)
     * @param string|null $theme Optional explicit override; otherwise local settings or default
     * @throws \InvalidArgumentException if naddr is invalid or not kind 30040
     */
    public function loadFromMagazine(string $magazineNaddr, string $theme = 'default'): SiteConfig
    {
        // Check if it's a coordinate (contains colons but doesn't start with naddr)
        if (str_contains($magazineNaddr, ':') && !str_starts_with($magazineNaddr, 'naddr')) {
            return $this->loadFromCoordinate($magazineNaddr, $theme);
        }

        $cacheKey = 'v4_site_config_magazine_' . md5($magazineNaddr);

        // Create a placeholder SiteConfig to use if fetch fails
        $placeholder = $this->createPlaceholderConfig($magazineNaddr, $theme);

        return $this->swrCache->read(
            $cacheKey,
            fn() => $this->fetchSiteConfigFromMagazine($magazineNaddr, $theme),
            $placeholder // Return placeholder on failure
        );
    }

    /**
     * Create a placeholder SiteConfig for when the real one can't be loaded
     */
    private function createPlaceholderConfig(string $naddr, string $theme): SiteConfig
    {
        return new SiteConfig(
            naddr: $naddr,
            title: 'Loading...',
            description: 'Content is being loaded. Please refresh the page.',
            logo: null,
            categories: [],
            pubkey: '',
            theme: $theme,
        );
    }

    /**
     * Fetch SiteConfig directly from magazine (internal fetcher for cache)
     */
    private function fetchSiteConfigFromMagazine(string $magazineNaddr, string $theme): SiteConfig
    {
        // Decode and validate
        $decoded = $this->decodeNaddr($magazineNaddr);

        // Verify it's a kind 30040 event
        if ($decoded['kind'] !== 30040) {
            throw new \InvalidArgumentException(sprintf(
                'Expected magazine event (kind %d), got kind %d',
                30040,
                $decoded['kind']
            ));
        }

        // Hosted rendering uses persisted events, including on a cache miss.
        $magazineEvent = $this->loadEvent($decoded);

        if ($magazineEvent === null) {
            throw new \RuntimeException(sprintf(
                'Could not fetch magazine event for naddr: %s',
                $magazineNaddr
            ));
        }

        // Build SiteConfig directly from magazine event
        $siteConfig = SiteConfig::fromEvent($magazineEvent, $this->normalizeCoordinate($magazineNaddr), $theme);

        $this->logger->info('Loaded SiteConfig from magazine', [
            'magazineNaddr' => $magazineNaddr,
            'theme' => $theme,
            'title' => $siteConfig->title,
            'categories' => count($siteConfig->categories),
        ]);

        return $siteConfig;
    }

    /**
     * Try to load event from database first (fast path)
     */
    private function loadEvent(array $decoded, bool $warm = false): ?NostrEvent
    {
        $event = $this->readEvent($decoded, $warm);
        if ($event === null || $event->kind !== (int) $decoded['kind']
            || strtolower($event->pubkey) !== strtolower($decoded['pubkey'])) {
            return null;
        }
        $identifiers = [];
        foreach ($event->tags as $tag) {
            if (($tag[0] ?? null) === 'd') {
                $identifiers[] = $tag[1] ?? null;
            }
        }

        return $identifiers === [$decoded['identifier']] ? $event : null;
    }

    /**
     * Load AppData from NIP-78 event
     */
    private function loadAppData(string $naddr): AppData
    {
        $decoded = $this->decodeNaddr($naddr);

        // Verify it's a kind 30078 event
        if ($decoded['kind'] !== 30078) {
            throw new \InvalidArgumentException(sprintf(
                'Expected AppData event (kind %d), got kind %d',
                30078,
                $decoded['kind']
            ));
        }

        $event = $this->readEvent($decoded);

        if ($event === null) {
            throw new \RuntimeException(sprintf('Could not fetch AppData event for naddr: %s', $naddr));
        }

        return AppData::fromEvent($event, $naddr);
    }

    private function readEvent(array $decoded, bool $warm = false): ?NostrEvent
    {
        if ($this->eventGateway instanceof LocalEventReadGatewayInterface) {
            return $this->eventGateway->findLocalByCoordinate($this->toCoordinate($decoded));
        }
        if ($warm) {
            return $this->eventGateway->findByCoordinate($this->toCoordinate($decoded), $decoded['relays']);
        }
        $this->logger->warning('Unfold host has no local event read gateway');
        return null;
    }

    /**
     * Decode naddr string to array with kind, pubkey, identifier, relays
     *
     * @throws \InvalidArgumentException if naddr is invalid
     */
    private function decodeNaddr(string $naddr): array
    {
        try {
            $decoded = new Bech32($naddr);

            if ($decoded->type !== 'naddr') {
                throw new \InvalidArgumentException(sprintf('Expected naddr, got %s', $decoded->type));
            }

            /** @var NAddr $data */
            $data = $decoded->data;

            return [
                'kind' => $data->kind,
                'pubkey' => $data->pubkey,
                'identifier' => $data->identifier,
                'relays' => $data->relays ?? [],
            ];
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException(sprintf('Invalid naddr: %s (%s)', $naddr, $e->getMessage()), 0, $e);
        }
    }

    /**
     * @param array{kind: int, pubkey: string, identifier: string} $decoded
     */
    private function toCoordinate(array $decoded): string
    {
        return sprintf(
            '%d:%s:%s',
            (int) $decoded['kind'],
            strtolower((string) $decoded['pubkey']),
            (string) $decoded['identifier'],
        );
    }

    /**
     * Invalidate cached SiteConfig for a given AppData naddr
     */
    public function invalidate(string $appDataNaddr): void
    {
        $cacheKey = 'v4_site_config_' . md5($appDataNaddr);
        $this->swrCache->invalidate($cacheKey);
        $this->logger->info('Invalidated SiteConfig cache', ['appDataNaddr' => $appDataNaddr]);
    }

    /**
     * Invalidate cached SiteConfig for a given magazine naddr
     */
    public function invalidateFromMagazine(string $magazineNaddr): void
    {
        $cacheKey = 'v4_site_config_magazine_' . md5($magazineNaddr);
        $this->swrCache->invalidate($cacheKey);
        $this->logger->info('Invalidated SiteConfig cache (magazine)', ['magazineNaddr' => $magazineNaddr]);
    }

    /**
     * Invalidate cached SiteConfig for a given coordinate
     */
    public function invalidateFromCoordinate(string $coordinate): void
    {
        $coordinate = $this->normalizeCoordinate($coordinate);
        $cacheKey = 'v4_site_config_coord_' . md5($coordinate);
        $this->swrCache->invalidate($cacheKey);
        $this->logger->info('Invalidated SiteConfig cache (coordinate)', ['coordinate' => $coordinate]);
    }
}
