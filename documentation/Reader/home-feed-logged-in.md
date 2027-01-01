# Unified discovery and author streams

The home page at `/` is the same reading destination for visitors and signed-in
readers. `/discover` redirects there. The former marketing-only and authenticated
home variants no longer compete with a separate tabbed Discover page.
This implements the editorial direction in the
[graph product design proposal](graph-product-design-plan.md), with the requested
single-stream behavior taking precedence over its older profile-tab suggestion.

## Content selection

| Surface | Retained sources |
|---|---|
| Home stream | Recent articles, featured writers’ articles, and recent public publication indexes for visitors and signed-in readers |
| Home sidebar | Up to one recent highlight and one recent comment on a public article, loaded by a separate Turbo frame |
| Author profile | Public articles, existing media kinds, highlights, locally stored authored publication indexes, authored/featured publications, reading lists and follow packs |
| Own profile | The public profile sources plus owner-only drafts |

The initial home stream uses the shared `view:articles:latest:v2` Redis view.
The warming command checks for persisted kind-0 profiles and embeds author
metadata in the view. If the view has no usable articles, home queries up to
50 recent candidates in PostgreSQL and checks their persisted profiles in one
batch. Signed-in readers’ stored mute lists apply to both paths. Reading Nook,
My Interests, and Subscriptions links provide access to personal content.

The sidebar requests `/home/recent-activity` as it comes into view. Refreshing
the stream also refreshes an already loaded sidebar. Each card is limited to
the preceding 24 hours by the event's creation time. Future timestamps are
excluded. If only one card qualifies, it appears alone. If neither qualifies,
the whole section disappears. The highlights archive and article discussions
retain their history.

Every 15 minutes, `app:fetch-recent-activity` requests up to 50 highlights
and 50 [article comments](../NIP/22.md) per configured local or content relay
in the same window. It skips known event IDs and passes new candidates through
the shared signature, author and deletion checks. The sidebar reads local
projections directly so new highlights, including exact event references,
can appear before the next archive cache refresh. No relay requests run on
the page load.

The sidebar checks up to 30 highlights for a nonblank `r` reference or a locally readable source and
up to 30 kind-1111 comments against public long-form article roots. The cards show an
excerpt, author, and date. The highlight shows web links and text references.
It links to a readable Nostr source when available, preserving
an exact event reference when present. The comment shows the source article's
title and opens its discussion. The activity response is private and marked
`no-store`.

Both streams also read up to 200 recent locally stored kind `30040` events
(globally on home, per author on profiles), including books, magazines, and
other publication indexes. They keep the latest locally selected revision per
author and case-sensitive identifier before applying suppression, deletion,
hidden-coordinate and viewer-mute checks. Scoped and sensitive indexes are
withheld; their metadata is never used as a fallback. Profile snapshots for
coordinates covered by this local window cannot replace a denied or newer
signed event. Rows link to the exact-event Bookshelf index viewer rather than
a slug-only magazine route. There is no synchronous relay fetch or child
resolution. The bounded window may omit older or heavily duplicated entries.

`ContentStreamBuilder` merges the selected records by descending source date.
Coordinate-backed article/collection revisions are deduplicated without folding
case-sensitive identifiers or merging drafts with published work. Source labels
survive deduplication. Equal-date rows use an identity tie-breaker.
Legacy collection snapshots without dates sort last.

The home stream also inserts featured-writer profile carousels as feed breaks.
They use the locally stored follow pack configured for the `ESSAYIST_WRITERS`
purpose (the same featured pack as Essayist), for visitors and signed-in
readers alike. Cards link to profiles and the originating pack. Missing or empty
packs produce no break.
Suppressed, muted, excluded and current-reader profiles are omitted. Pack order
is preserved, up to 24 profiles are displayed per page, and larger packs rotate
their starting point on subsequent pages. Metadata is resolved in a bounded
batch from local cache and database, without scheduling refreshes on misses.
The source is the `follow_pack_source` row with purpose `essayist_writers`;
its `39089:<author hex>:<d-tag>` coordinate must refer to a follow-pack event
already stored locally. There is currently no source-configuration UI.
An operator can configure the existing site source with a database upsert,
substituting the coordinate of the intended locally stored public pack:

```sql
INSERT INTO follow_pack_source (purpose, coordinate, created_at, updated_at)
VALUES ('essayist_writers', '39089:<author hex>:<d-tag>', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
ON CONFLICT (purpose) DO UPDATE
SET coordinate = EXCLUDED.coordinate, updated_at = EXCLUDED.updated_at;
```

This also changes the featured pack on the Essayist home page.

Recommendations are inserted after five and, when there are enough entries and
profiles, fifteen content rows; short or empty streams still show one carousel.
They do not consume pagination slots or affect content ordering. Carousel
navigation supports touch, keyboard and buttons. If the carousel controller is
unavailable, its profile links remain horizontally scrollable. The initial home
response includes the stream cards.

Both streams paginate the merged results at 20 rows per page. Profile pagination
uses the local windows of up to 500 author articles, 50 highlights, and 200 media
records.

## Rendering and navigation

Below the home search form, a compact, wrapping topic navigation restores the
former Discover page's six main categories. Both visitors and signed-in readers
see the same links, sourced from `ForumTopics::TOPICS`. Each opens the existing
`/topics?main=…` category page; it does not filter or reload the home stream.
For signed-in readers with a Nostr identity, a locally stored kind `10015`
event adds a My Interests link, including when the event has no public tags.
Locally available named interest sets (kind `30015`) come from the existing
interest-set resolver, including sets followed by reference and the reader's
own sets with public topic tags. Set links retain their author and identifier,
including empty identifiers, to distinguish identically named coordinates.
Nothing is fetched from relays while rendering these shortcuts.

- `HomeFeedController` renders `home.html.twig` for normal home visits and a
  stream fragment for Turbo frame navigation. `/home/stream` remains the refresh
  endpoint and retains explicit priority over the vanity-profile pattern.
- Old `/home/tab/{tab}` links lead to the unified home.
- Author npub/vanity entry points and ordinary old tab URLs lead to the profile
  `stream` route. Legacy frame endpoints remain compatible for existing callers.
- `HomeFeedController` reuses the existing source-selection functions.
  `FeaturedWritersFeed` is shared with the standalone featured-writers page.
- `AuthorController` reads public articles directly from the repository and
  media/highlights from their existing local adapters. Draft lookup and inclusion
  happen only after the authenticated identity matches the profile owner.
- Editorial profile relationships remain worker-built. A cold overview cache
  does not synchronously scan publications and does not prevent other work from
  appearing.
- `content--stream` uses one multi-topic Mercure connection on a profile.
  New content reveals a notice; it does not replace the reader's position
  automatically. Refresh is explicit, and disconnect closes the connection.
- Personal stream responses are private/no-store. Home/profile pages opt out of
  Turbo snapshot caching; no event bodies are stored in browser feed caches.
- Pagination URLs survive reload and browser navigation. Home renders the
  requested page directly on a reload. Profile pagination stays in its own frame.
- Collection covers use the article card's responsive position beside the text
  and hide at the same narrow container width. Covers remain uncropped, and
  collections without an image use the full row width for their text.

The shared navigation keeps Discover, Reading Nook, and Newsroom visible with
workspace-local links underneath. Existing paper/ink/green tokens, serif headings,
square edges and no elevation carry through stream rows and shared previews.
Preview identity fields live in a native disclosure; warning gating and ordered
references are unchanged. Reading Nook has one section navigator rather than a
duplicate navigator/count dashboard in the context rail. Action menus use
ellipsis rather than the expansion/addition plus sign.

## Boundaries

This is a presentation and feed convergence, not every future phase of the design
proposal. It does not introduce a new split-pane selection/history model, broader
graph resolution, viewer switches, low-data mode, commercial offer reconciliation,
or a new payment bundle. Existing lazy workspace disclosures and authorization
remain authoritative.

The old tab controllers still serve unrelated consumers such as the Essayist
surface; they are not removed globally. No database rows, roles, collections,
subscriptions, or historical migrations are deleted. The reason for retiring
the two home variants and profile tab navigation is the requested coherent feed
and reduction of apparently empty profiles, not a measured production-usage claim.

## Related documentation

- [Reading Nook](reading-nook.md)
- [Event workspace contract and delivered capabilities](event-workspace-iteration-plan.md)
- [Follow-pack setup](../Newsroom/follow-pack-setup.md)
- [NIP-51 lists](../NIP/51.md)
