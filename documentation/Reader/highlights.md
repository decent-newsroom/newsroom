# Highlights

## Overview

Highlights are Nostr kind 9802 events (NIP-84) — user-selected excerpts from articles. They are fetched from relays, persisted to the database, and displayed on article pages and a dedicated highlights feed. Logged-in users can create highlights by selecting text in an article.

## Architecture

| Component | File |
|-----------|------|
| Entity | `src/Entity/Highlight.php` |
| Service | `src/Service/HighlightService.php` |
| Guest source visibility | `src/Service/Reader/HighlightSourceVisibility.php` |
| Projector | `src/Service/HighlightProjector.php` |
| Fetch command | `src/Command/FetchHighlightsCommand.php` |
| Cache command | `src/Command/CacheLatestHighlightsCommand.php` |
| Feed controller | `src/Controller/Reader/HighlightsController.php` |
| Display tags | `src/Service/Reader/HighlightTags.php` |
| Publish controller | `src/Controller/Newsroom/HighlightController.php` |
| Stimulus controller | `assets/controllers/nostr/nostr_highlight_controller.js` |
| Toggle controller | `assets/controllers/ui/highlights_toggle_controller.js` |
| CSS | `assets/styles/04-pages/highlights.css` |

## Display

- **Article page bottom**: Highlights shown after comments, styled similarly to the comment section
- **Inline highlighting**: Existing highlights are marked inline in the article text (toggled via button)
- **Highlights feed**: `/highlights` reads the latest highlights from Redis or PostgreSQL. Both paths include highlights without an article coordinate.
- **Standalone highlight**: Open a highlight from the feed, article, or home sidebar to see
  the full quote, reader attribution, date, and any accompanying note. Its
  `/e/{note-or-nevent}` permalink resolves
  the exact locally stored event, with a signed Highlight projection as a fallback.

The feed and standalone page show the signed excerpt and optional `comment`.
They omit the surrounding `context` passage. Each nonblank `r` value appears in
order, including repeated references. Newsroom links valid HTTP(S) URLs and
displays other strings as escaped text, such as a book title and page number.
A `mention` marker distinguishes a reference in the comment from a source.
Labels (`l`) show their namespace when supplied, and
`t` tags appear as hashtags. These annotations remain visible alongside a
readable Nostr source preview. An exact `e` reference takes precedence over
an address (`a` or `A`). See [NIP-84](../NIP/84.md) and [NIP-32](../NIP/32.md).

### Standalone interactions

Standalone highlights use the article interactions bar. Its controls target
the exact highlight event. The quote, toolbar and comment composer render
immediately, and the discussion loads separately with a fresh visibility check.

When the highlight and its source are locally readable and the highlight has no
content warning, the page offers comments and replies, likes, reposts,
bookmarks, sharing, and payment controls where the highlighter has configured
them. Comments (NIP-22), likes (NIP-25), reposts (NIP-18), bookmarks (NIP-51),
and Lightning zaps (NIP-57) reference the highlight's exact event ID. The
source preview links to the original event ID or address from the highlight.
The like and repost counts use local events. Signed likes and reposts are
persisted and queued for relay delivery through the existing interaction worker.
Bookmarks preserve the existing public tags and encrypted list content.

Signed-in readers can still open highlights with sources that are only
available externally or have yet to resolve locally. The page shows their
quote without the interaction toolbar. Highlight pages are private and exclude
Turbo snapshots.

### Guest source availability

Guests can read a public highlight with a nonblank string in an `r` tag even
when it has no Nostr source or the referenced event is unavailable. The quote
and references remain visible. A Nostr preview and interaction controls still
require a readable local source. Without an `r` reference, guests need a
locally readable source to see the highlight. This applies to the home and profile streams,
profile highlights, `/highlights`, article highlight frames, direct highlight
pages, reply root cards, and highlights embedded in other content. If neither
condition holds, a direct page returns 404 and replies remain visible
without their unavailable highlight root. Signed-in readers retain the existing
deferred and external-source behavior.

The check uses the highlight's persisted tags, not an article-shaped Redis
placeholder. A valid lowercase `e` tag identifies an exact event and takes
precedence over any coordinate; a missing exact event is not replaced by a
newer coordinate revision. Otherwise an `a`/`A` address is matched by kind,
author, and case-sensitive identifier against the local source selected by the
existing preview loader. A local longform Event also needs its matching readable
Article projection; an Article-only fallback must have a verified signed event.
Existing source access, scope, and sensitive-content protections still apply.
Guests never receive a preview of a restricted or unresolved Nostr source.
These checks do not fetch from relays or the Books API, and do not
mutate the shared highlight caches. Source availability is checked again on
each request, before counts and pagination. Viewer-dependent highlight pages
and article frames also avoid shared HTTP caching and Turbo snapshots, so a
previous signed-in view is not restored after logout.

Embedded highlights are resolved after shared HTML caches are read, including
hosted Unfold content. Older cached event cards are rebuilt from their original
content for guests without changing the shared cache. Guest reconstruction and
embedded-highlight body rendering use local metadata without scheduling profile
refreshes; third-party rich embeds in those guest-rendered portions are shown as
links rather than fetching their providers on each request. Signed-in rendering
keeps its normal metadata and rich-embed behavior. When older cached cards have
no original content, their HTML is withheld rather than shown without a source
check.

### Kind 30041 source chapters

When a highlight references a kind `30041` chapter, the feed keeps the highlight's own coordinate even if an Article with the same author and slug appears in the Redis view. For signed-in readers, the chapter card reads the local `event` table first, then queries the Books API by author and `d` tag. An exact API result is hydrated into a temporary `Event` for rendering and cached briefly; no local database row is created. If neither source has the chapter, the existing fetch action searches relays asynchronously. Guests see the chapter preview only when the chapter is locally stored. The standalone and magazine chapter views use the same read-only Books API lookup before their relay-loading fallback. Other source kinds keep their existing lookup path.

## Creating Highlights

When a logged-in user selects text in an article:

1. A floating "Highlight" button appears near the selection
2. Clicking it triggers the `nostr--highlight` Stimulus controller
3. The controller builds a kind 9802 event per NIP-84:
   - `.content` = the selected text
   - `a` tag = `30023:<pubkey>:<slug>` (article coordinate)
   - `p` tag = article author pubkey with `author` role
   - `context` tag = the surrounding paragraph text (optional)
4. The event is signed via the user's Nostr signer (NIP-07/NIP-46)
5. The signed event is POSTed to `/highlights/publish`
6. The backend verifies the signature, publishes to the user's + author's relays, and persists locally for immediate display

## Coordinate Consistency

Highlights are stored with an `articleCoordinate` matching the format `kind:pubkey:slug` (e.g. `30023:<hex-pubkey>:<d-tag>`). All ingestion paths (cron fetch, async refresh, publish endpoint) extract the coordinate from the event's own `a` tag when available. Different clients may use different kind prefixes for the same article (e.g. `30024` for a draft coordinate vs `30023` for the published version), so **all repository queries match on the `pubkey:slug` suffix** rather than requiring an exact full-coordinate string match. The Redis cache key is likewise normalised to `pubkey:slug` so that all kind variants share one cache entry and invalidation works regardless of which kind prefix was used when saving.

## Caching Strategy

Highlights use a two-tier read-only cache to minimise article page load latency. **No relay refresh is triggered during a web request** — article pages serve whatever is already cached.

1. **Redis (hot cache, 10 min TTL)**: For signed-in readers, `getHighlightsForArticle()` checks Redis first. On hit, the response is returned with zero DB queries.

2. **PostgreSQL (warm cache)**: On Redis miss, highlights are loaded via `findByArticleCoordinateDeduplicated()` — a DB-level dedup query (GROUP BY `MD5(content||pubkey)`) that avoids pulling duplicate rows into PHP. The result is written back to Redis for subsequent requests. Guest article frames read fresh highlight references from PostgreSQL and check source availability without changing the shared Redis entry.

3. **Async ingestion (cron + relay workers)**: Highlights are fetched from relays and persisted to the database entirely in the background by cron jobs (`app:fetch-highlights` every 30 min, `app:cache-latest-highlights` every 30 min) and relay subscription workers. The highlights feed does not dispatch a fetch on a cache miss. After saving new highlights the Redis key is invalidated so the next page load picks up fresh data.

**Compound index**: `idx_article_coordinate_cached_at` on `(article_coordinate, cached_at)` covers both aggregate and per-coordinate lookups in a single B-tree scan.

## Cron Schedule

- `*/15 min`: Fetch highlights from relays to database
- `*/30 min`: Cache latest highlights to Redis views

## Lessons Learned

- **Performance**: Highlights fetch was moved entirely out of the web request path. Article pages serve only from Redis/DB cache — no relay calls and no async message dispatches. Relay ingestion runs exclusively in cron jobs and relay subscription workers.
- **Feature gate removed**: The `HIGHLIGHTS_ENABLED` env flag was removed after the async refactor solved the original performance concern.
- **Coordinate mismatch bug**: Fixed an issue where `FetchHighlightsCommand` stored coordinates from the event's `a` tag, while `RefreshArticleHighlightsHandler` used the controller-supplied coordinate. Both now canonicalise from the event's `a` tag.
- **Redis cache layer**: Added a Redis → DB two-tier cache for signed-in article frames. Guest frames use a fresh database read so source availability is never inferred from a stale cache.
- **Query consolidation**: Replaced multiple DB queries per page load with a single `findByArticleCoordinateDeduplicated()` call using DB-level deduplication via `GROUP BY MD5(content||pubkey)`.
- **Multi-relay queries**: Highlights are now fetched from both the local strfry relay and default relays for broader coverage.
- **Suffix-based coordinate matching**: Exact `article_coordinate = :coord` queries missed highlights stored with a different kind prefix (e.g. `30024:` vs `30023:`). Switched all repository queries to LIKE `%:pubkey:slug` suffix matching and normalised the Redis cache key to `pubkey:slug`, making highlight-to-article mapping resilient against kind prefix differences.
- **Generic-ingestion projection gap**: Highlight events ingested via the gateway, follow/author content fetches, or relay subscription workers were only being persisted to the generic `event` table — never to the `highlight` table the article page reads from. They appeared on `/highlights` (which reads from `event`) but not on the referenced article. `HighlightProjector` is now invoked from `GenericEventProjector` for every kind:9802 event, mirroring it idempotently into the `highlight` table and invalidating the per-article Redis cache. Coordinate extraction accepts `30023`, `30024`, `30040`, and `30041` `a`-tag prefixes so drafts and publication content are mapped too.
