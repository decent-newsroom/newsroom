# Home and Topics performance

## Home

The home response includes the first visible batch of stream cards. The same
stream action serves the Turbo frame for pagination and the refresh button.
Direct page links still render a complete page. The home response and stream
fragment are private and marked `no-store` because their content can depend on
the signed-in reader.

The legacy `/discover` URL redirects permanently to `/`. Browsers can reuse
the redirect for one day. The sitemap advertises the canonical home URL.

The [home stream](home-feed-logged-in.md) reads recent articles from Redis with
a bounded PostgreSQL fallback. It also reuses a short-lived Redis list of
featured article IDs and resolves missing bylines for visible article rows.
Featured-writer selection reads only writer keys. The recommendation carousel
loads the latest matching follow-pack revision by its signed identifier.
The right sidebar loads highlights and comments in its own Turbo request.

Every five minutes, `app:cache-home-publications` prepares display fields for
the latest 200 publication revisions in the Redis-backed `articles.cache` pool.
Home reads the current ordered IDs from PostgreSQL and fetches full events only
for revisions missing from the snapshot. New restricted revisions supersede
older public cards. Removals, tombstones, hidden coordinates, author moderation
and viewer mutes still take effect at read time. A missing or expired snapshot
uses the bounded database read.

PostgreSQL indexes kind 30040 by creation time and event ID in feed order.
The home feed batches visible publication and article bylines together.
If the featured article or publication lookup fails, the page shows the
remaining authorized rows and a status message. The application log records
the failing source and warns when either lookup takes at least one second.

## Topics

The bare `/topics` page skips article search. Predefined main categories,
subcategories, and taxonomy tags share ordered article IDs for equivalent tag
sets. The Redis cache keeps nonempty selections for 60 seconds. Other `?tag=`
searches use the active search backend directly. The database supplies current
public article records on cache hits, so recently removed or restricted rows
are omitted. Card bylines load in one local metadata batch.

## Assets

The shared AssetMapper entry point loads common styles and application behavior.
Editor, administration, analytics, settings, and media manager styles load with
their corresponding pages. Prism loads when a language-marked code block is
present. KaTeX loads when a math controller detects math, or when the editor
needs formula support. Wizard, roadmap, changelog, user search, curation and
reading-list styles load on the pages that use them. Stimulus loads charting
and CodeMirror controllers on demand.

The root service worker registers after window load on ordinary visits. It
warms core shell assets from the compiled manifest and caches public immutable
fingerprinted assets for subsequent visits. Page navigations, feed fragments
and API requests continue to use the network. The same registration handles
chat push notifications and retains existing subscriptions during upgrades.

## Measuring impact

Compare `/`, `/topics`, and a frequently visited filtered Topics URL with both
warm and cold caches. Record p50 and p95 time to first byte and time to the
first visible card, plus the number and size of stylesheet and JavaScript
requests. Include a signed-in home load, a frame pagination click, a stream
refresh, and a separate timing for the recent-activity request.
