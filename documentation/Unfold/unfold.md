# Unfold (Hosted Magazines)

## Overview

Unfold is a self-contained bundle (`packages/unfold-bundle/`) that renders magazines on custom subdomains. Each `UnfoldSite` entity maps a subdomain to a magazine coordinate, and the bundle handles routing, theming, and content rendering.

## Architecture

| Component | File |
|-----------|------|
| Bundle | `packages/unfold-bundle/src/UnfoldBundle.php` |
| Site controller | `packages/unfold-bundle/src/Controller/SiteController.php` |
| Theme controller | `packages/unfold-bundle/src/Controller/ThemeAssetController.php` |
| Request listener | `packages/unfold-bundle/src/EventListener/UnfoldRequestListener.php` |
| Host resolver | `packages/unfold-bundle/src/Http/HostResolver.php` |
| Route matcher | `packages/unfold-bundle/src/Http/RouteMatcher.php` |
| Config loader | `packages/unfold-bundle/src/Config/SiteConfigLoader.php` |
| Content provider | `packages/unfold-bundle/src/Content/ContentProvider.php` |
| Context builder | `packages/unfold-bundle/src/Theme/ContextBuilder.php` |
| Handlebars renderer | `packages/unfold-bundle/src/Theme/HandlebarsRenderer.php` |
| SWR cache | `packages/unfold-bundle/src/Cache/StaleWhileRevalidateCache.php` |

## Dynamic Subdomain Routing

The `UnfoldRequestListener` intercepts requests, checks if the hostname matches a configured subdomain, and routes to the Unfold controllers. The `base_domain` parameter (from `BASE_DOMAIN` env) determines what constitutes a subdomain.

## Publication Identity And Settings

An Unfold is permanently identified by one root `30040:<pubkey>:<dtag>` magazine
coordinate. The index events supply publication content and navigation. Local
settings, keyed by that coordinate, persist the selected theme and owner footer
links separately from subdomain hosting and subscription billing. Existing sites
without settings use the default theme and an empty owner-link list.

[Setup and local settings](site-creation-signing.md) work without fetching,
signing, or publishing kind `30078`. Legacy AppData loading is compatibility-only.
A custom portable definition event remains planned; current owner administration
uses the bundle's implemented publication context.

Category content assignment supports articles (`30023`), chapters (`30041`),
wiki entries (`30818`), and community-authored NIPs (`30817`). Hosted reading
uses author-qualified type paths; see
[publication administration](publication-admin.md#multi-kind-public-reading)
for formats, identity rules, and the separation from article authoring.

## Theming

Themes use Handlebars templates rendered by `HandlebarsRenderer`. Theme assets are served by `ThemeAssetController` from the `publication/` directory.

## Caching

Hosted page and discovery reads use existing cache entries, including stale
entries, without writing or scheduling a refresh. On a miss or placeholder,
they compute from locally persisted events in memory; missing publications show
the loading placeholder and missing references are omitted. Rendered HTML is
sanitized in memory on a cache miss. Missing or outdated compiled themes are
also compiled in memory rather than written on a request.

Hosts must implement `LocalEventReadGatewayInterface` for event hydration during
page reads. A host without it can serve already cached data and graph results,
but cannot fall back to the potentially network-capable `EventReadGatewayInterface`.
Host implementations of tree, profile, comment and markdown contracts used for
rendering must likewise be local-only. Newsroom's adapters use local event and
profile reads; explicit publishing and background refresh retain their own
network-capable paths.

Warm-up runs every 30 minutes via cron. The cache's passive `read` and explicit
`refresh` APIs separate page reads from synchronous warming. Legacy `get` retains
its original SWR behavior for non-page callers.

The `SiteConfigCacheWarmer` performs the following steps when warming:

1. **Network refresh**: When the host supplies `PublicationRefreshInterface`, it can fetch and ingest available publication events into local storage and graph tables. Refresh can fail or be incomplete.
2. **SiteConfig reload**: Explicitly refreshes the cached root config from local storage, or from the generic gateway when the host has no local gateway.
3. **Content cache warm**: Invalidates and explicitly repopulates category, nested category, and root content caches. A generic host without a local gateway may use its network-capable gateway during this explicit operation.

Local misses remain misses until events are ingested or a subsequent warm
populates caches; no page read starts network work. Existing cached entries can
remain stale until invalidation, expiry, or warming.

## Zaps on Unfold Pages

Unfold pages include basic zap invoice support — resolving the magazine author's `lud16` address and displaying a Lightning QR code.

## Package boundary

The application consumes `decent-newsroom/unfold-bundle` through the local
`packages/unfold-bundle` Composer path repository at `@dev`. Its namespace is
`DecentNewsroom\UnfoldBundle`. Package code owns rendering, theme resources,
route/service configuration, cache orchestration, and publication administration.

The package uses contracts in `src/Contract/` relative to the package root.
Newsroom supplies adapters in `src/Unfold/` for the site registry, local settings,
event reads, publication tree lookup/refresh, profile metadata, comments, markdown
conversion, and administrator identity. The `UnfoldSite` Doctrine entity,
event/graph storage, subscription billing, and platform moderation remain
host-owned. The optional zap invoice contracts do not move Newsroom's current
LNURL endpoint into the package.

`PublicationContext` and owner administration are implemented; see
[publication administration](publication-admin.md). The earlier prerequisite to
create that context is complete. Independent distribution and standalone-host
validation remain future work, separate from the completed internal Composer
extraction. Package specs in `packages/unfold-bundle/Specs/` record planned
extensions and remaining portability work.

Hosts supply cache pools; themes remain trusted, read-only package resources.
Previously compiled templates may still be read from the configured cache
directory, but page rendering does not populate it. Cron scheduling and container
configuration stay in the host application.
