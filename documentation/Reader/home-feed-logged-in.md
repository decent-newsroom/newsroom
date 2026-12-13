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
| Public home | Recent articles, featured writers' articles, public highlights, recent public publication indexes |
| Signed-in home | Public discovery plus discussed/followed/interest articles, the selected follow pack's articles, followed authors' highlights and long-form comments, local subscription updates |
| Author profile | Public articles, existing media kinds, highlights, locally stored authored publication indexes, authored/featured publications, reading lists and follow packs |
| Own profile | The public profile sources plus owner-only drafts |

No new event kinds, entitlements, payment terms, or relay discovery mechanisms
are introduced. Newsstand, Bookshelf, topics, search, collection management and
focused reading/editing routes remain available. Subscription notifications are
labeled as local updates; visiting home never marks them seen or read.
Recent public articles retain the persisted kind-0 author eligibility check;
the recent source does not queue missing profile metadata to fill its list.
Home follow-based selections now use the latest locally stored kind-3 list.
If it is missing, those selections are empty until independent ingestion
supplies it; a home read does not fetch the list from relays. The follows,
discussed and personal article tabs and nested profile bylines use local
metadata without scheduling profile refreshes.

The home stream shares one local follow lookup between articles and activity,
and one strict mute lookup between stream filtering and publication indexes.
Readers without a linked Nostr key can still open discovery.
Discussed articles and their comment counts use the newest 2,000 locally stored
comment events, selected with a partial index before parsing root tags.
Activity reference titles and subscription update details are loaded only for
rows on the current page. Subscription visibility is checked before pagination.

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
case-sensitive identifiers or merging drafts with published work. Highlights
shared by public discovery and followed-author activity appear once. Source
labels survive deduplication. Equal-date rows use an identity tie-breaker.
Legacy collection snapshots without dates sort last instead of appearing new.
Local update records remain distinct notification rows.

The home stream also inserts featured-writer profile carousels as feed breaks.
They use the locally stored follow pack configured for the `ESSAYIST_WRITERS`
purpose (the same featured pack as Essayist), for visitors and signed-in
readers alike. If no site pack is configured, signed-in readers see members
of their own selected pack instead, labeled accordingly; that pack continues
to supply articles separately. Cards link to profiles and the originating pack, and do not follow
anyone or alter a kind-3 list. Missing or empty packs produce no break.
Suppressed, muted, excluded and current-reader profiles are omitted. Pack order
is preserved, up to 24 profiles are displayed per page, and larger packs rotate
their starting point on subsequent pages. Metadata is resolved in a bounded
batch from local cache and database, without scheduling refreshes on misses.
The source is the `follow_pack_source` row with purpose `essayist_writers`;
its `39089:<author hex>:<d-tag>` coordinate must refer to a follow-pack event
already stored locally. There is currently no source-configuration UI. Without
that row, visitors see no suggestions; signed-in readers need a locally stored
selected pack. A configured site pack without a local event produces no break.
An operator can configure the existing site source with a database upsert,
substituting the coordinate of the intended locally stored public pack:

```sql
INSERT INTO follow_pack_source (purpose, coordinate, created_at, updated_at)
VALUES ('essayist_writers', '39089:<author hex>:<d-tag>', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
ON CONFLICT (purpose) DO UPDATE
SET coordinate = EXCLUDED.coordinate, updated_at = EXCLUDED.updated_at;
```

This also changes the featured pack on the Essayist home page. Readers can
choose their own fallback pack at `/settings/follow-pack`.

Recommendations are inserted after five and, when there are enough entries and
profiles, fifteen content rows; short or empty streams still show one carousel.
They do not consume pagination slots or affect content ordering. Carousel
navigation supports touch, keyboard and buttons. If the carousel controller is
unavailable, its profile links remain horizontally scrollable. The initial home
response includes the stream cards.

Both streams paginate the merged results at 20 rows per page, not one page per
content type. Existing source bounds still apply: for example personalized
articles 60, selected-pack articles 50, activity 60, updates 50, author articles
500, highlights 50, and the media service's existing 200-record local window.
All 200 media records can now participate in profile pagination, rather than
only the former first 24. These are bounded local selections, not complete
Nostr-network inventories.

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
  appearing. A visible pending message distinguishes that state from absence.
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
