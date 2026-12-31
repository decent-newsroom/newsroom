# Bookshelf Reader and Directory Resolution

The reader offers a “Read as magazine” link when its index or a locally known
containing index resolves to the same publication in the magazine reader.
Containing indexes are discovered locally; a magazine that has not been stored
locally may therefore be absent. The magazine route opens the latest revision.

The separate directory-reference disclosure uses the shared native lazy shell in
My Books and, at most once per page beside drives, Reading Nook. Both use the same local-only owner
endpoint. `EVENT_WORKSPACE_EXPANSION_ENABLED` defaults to `true`; setting it to
`false` hides these disclosures and returns 404 from
`/bookshelf/my-books/references`, without gating My Books, reader, or directory
publish/removal routes. It does not change freshness or containing-index lookup.
See the [workspace iteration plan](event-workspace-iteration-plan.md#shared-step-2-disclosure-shell-and-rollback)
for rollback and remaining Step 3+ deferrals.

`/bookshelf/my-books` reads the last locally synced or published copy of the signed directory and resolves one page of saved books at a time.

## Overview

The My Books list is a parameterized replaceable kind `30045` event with the
stable `d` tag `my-book-collection`. Publishing and the existing login sync
update the local directory. Opening the page reads that copy. A directory
published elsewhere appears after the instance syncs it.

My Books resolves up to 10 references per page in signed order. It reads the
configured Books Elasticsearch index directly, then uses one bounded local
Event database lookup for the remaining references. Successful matches survive
a later provider failure. A healthy miss stays missing. Index or database
failures without readable cards produce the unavailable state. Partial results
remain visible with their missing count.

Explicit `e` references and `a[3]` version pins stay bound to their exact event
IDs. A pinned address result must also match its coordinate. Unpinned
coordinates use the first provider that resolves them. When a provider returns
multiple candidates, the newest timestamp wins, with the lowest event ID as
the tiebreaker. This keeps refresh work off the page at the cost of seeing a
newer unpinned revision only once the Books index contains it or stops returning
the older revision. A cold exact pin is missing even when the database holds a
newer revision at that coordinate. Local candidates must retain a valid event
shape and signed `d` tag; a derived database identifier cannot manufacture a
book. Scoped indexes, suppressed authors, and hidden coordinates do not expose
cards and count as missing. Existing card ordering, coordinate deduplication,
and per-reference match counting are retained.


When a reader opens a book, the continuous reader obtains its exact kind
`30040` source from the exact-event cache, PostgreSQL, or the Books index. The
reader displays direct numeric-kind `a` references in signed tag order. Other
public addressable kinds resolve from the local Event database and use the
generic event body; unsupported or unavailable targets remain visible as
unavailable. Drafts and scoped or sensitive events are not exposed. The table of contents and collapsed disclosures use each
nested index's signed title, with its identifier as a fallback when a title is
unavailable. Opening a disclosure loads the index's outline, introduction, and
direct chapter bodies together. Each loaded
index has its own table of contents. Repeated references remain separate
occurrences. Missing or invalid references stay visible as unavailable;
version pins resolve by exact event ID and must match the referenced
coordinate. Article references resolve against the local Article repository,
including projections without an Event row. The article access policy and
signed revision are checked before Markdown is rendered; unavailable or
restricted articles retain their original positions. The root publication index uses the exact-ID cache and local Event
database, with the Books index available for misses. Nested indexes and chapter
events come from the Books Elasticsearch index. The reader batches exact pins
by event ID and unpinned references by full address, including empty identifiers.
Each unpinned address gets its own newest revision, with the lowest event ID
as the timestamp tiebreaker. Lookup misses and index outages leave those
references unavailable in their original positions. An available index with
missing chapter events can still render a reader shell.

Each reader index renders up to 500 direct occurrences. The first load resolves
direct nested indexes to label the disclosures. Their introductions and chapter
bodies load when their disclosures open. Traversal is limited to six levels.
Cycles are detected on the current
path, so a shared index can still appear elsewhere. Each fragment re-resolves its
occurrence path from the exact root and rechecks every ancestor. The reader checks
author suppression, hidden coordinates, scope, and sensitive tags before exposing
metadata or contents. An `s` tag can carry a source URL, as in the Gutenberg
catalog. The Newsroom workspace determines publication scope independently of
that tag. Blocked references stay unavailable. The response is
private and no-store. If the source index cannot
be obtained, the reader returns an explicit unavailable page with a retry link
and logs a warning.

The continuous reader, public Bookshelf indexes and chapters, containing-index
links, and featured Bookshelf views skip read-time NIP-51 viewer-mute and NIP-09
deletion lookups. A muted author's book or a deleted revision that is still
available from a source or cache can appear in these views. Ingestion still
applies NIP-09. The private directory-reference disclosure, linked article
previews, and Reading Nook retain their own access policies.

## Flow

1. An authenticated reader opens `/bookshelf/my-books`.
2. `BookshelfDirectoryService` reads the signed directory from local storage and extracts book references.
3. The controller slices the visible page before requesting publication metadata.
4. The resolver queries the Books index, then resolves the remaining exact IDs
   and unpinned coordinates from the local Event database. Missing targets stay
   visible as unavailable references.

## Loading one index at a time

The book response includes the root TOC, its optional introductory body, and
all readable direct chapter bodies in signed order. TOC links scroll to the
rendered occurrences. Every level batches both chapter and nested index
references. Missing chapters keep their TOC position and unavailable state.
Conversion failures fall back to escaped source for the affected chapter.

Opening a nested index assigns the frame's source and starts one Turbo request
to `/bookshelf/{id}/contents` with its signed occurrence path. The frame can load
below the viewport as soon as its index opens. The response renders the index's
introduction and direct chapter bodies. Its own nested indexes start closed.
The shared Turbo queue limits requests for open disclosures to four at a time.
An unavailable index offers a retry against the same signed URL.

Nested requests retain exact ancestor revisions. The earlier signed URLs at
`/bookshelf/{id}/chapter/{position}` and `/bookshelf/{id}/index-body` remain
usable for existing callers.

Bookshelf cards and the continuous reader derive the displayed language from
the first non-empty NIP-32 `l` label in the `ISO-639-1` namespace. Other
labels, including licenses and unscoped labels, are not languages. An `L`
namespace declaration is not required for this lookup, and signed tags remain
unchanged. See [NIP-32](../NIP/32.md).

The canonical index reader is `/bookshelf/{id}`. Legacy links to
`/bookshelf/index/{eventId}` redirect permanently to that reader. Existing
local-metadata TOC fragments remain available through
`/bookshelf/index/{eventId}/contents`, with 50 occurrences per page. It does
not load chapter or article bodies with the TOC.

Every fragment checks its source and traversal access independently.
Signed order, duplicate occurrences, exact version pins, and unavailable entries
are retained. Public index TOCs use the local database. The continuous reader
can also query Elasticsearch.

### Reader cache

The continuous reader can read existing entries in Symfony's shared `cache.app`
pool under versioned `bookshelf_reader_v1_` keys for exact root index snapshots,
parsed references, and tag-only outlines. The reader fills the cache for successfully converted chapter and
index introduction HTML. These entries expire after 30 days and are keyed by
exact event ID, source content hash, and the installed AsciiDoc converter
revision. Duplicate chapter occurrences and later requests can reuse the same
conversion. Cache reads and writes are best effort, and the reader can return
freshly converted HTML if the cache is unavailable.

Pinned nested indexes and chapters use their exact event IDs in Elasticsearch.
Missing targets and conversion failures are not
cached, so a retry can recover immediately.

The cache stores data and rendered bodies, not authorization decisions or whole
HTTP responses. Each request verifies signatures and ancestor relationships and
checks author suppression, hidden coordinates, scope, and sensitivity before
using cached content. A nested request checks the traversed path as it resolves
each index. Fragment responses remain private/no-store so a
browser cache cannot bypass those checks. Clearing `cache.app` also clears
the reader cache. Subsequent reads rebuild converted HTML as needed.

## Continuous reader layout

The continuous reader and chapter list use shrinkable single-column grid tracks
in `assets/styles/04-pages/bookshelf.css`. Grid items can shrink within the
application shell's main column; long titles, metadata and links wrap without
expanding it. Chapters retain their 76ch reading measure. Images and embedded
media are capped to the chapter width, while wide code blocks, tables and display
math scroll locally. The chapter body also provides horizontal scrolling for
other oversized rendered content instead of clipping it or widening the viewport.

## Book detail navigation

Book detail pages at `/bookshelf/book/{slug}` also link directly to the
continuous reader for the displayed book's exact event ID. Chapter links remain
available. Both book detail pages and the continuous reader show a lazy
"Contained in index" section. The reader loads it through
`/bookshelf/{id}/containing-indexes`, and the detail page uses
`/bookshelf/index/{eventId}/containing-indexes`, when the frame enters the
viewport. The reader resolves the displayed index from the local database or
Elasticsearch and checks its access before looking for parents. It lists locally known current kind
`30040` indexes referencing that book coordinate, excluding mismatched version
pins, hidden indexes, suppressed authors, and sensitive
metadata. It uses the displayed
index's exact event ID when checking version pins, and is omitted when no
readable parent is found. Parent discovery inspects at most the 50 newest local
referencing events (lowest event ID first on timestamp ties) and checks each
parent's current local revision; links removed from that revision are not shown.
No remote discovery is added. Links open `/bookshelf/{id}` with the
displayed parent's exact local revision, not the generic NIP-19 route (which may
classify an index as a magazine). Same-slug authors and old pinned revisions
remain distinct. Existing magazine classification/routes and slug-based book
detail chapter/actions are unchanged.

The legacy ordered TOC fragment remains available through
`/bookshelf/index/{eventId}/contents`. Each TOC page resolves at
most 50 visible local occurrences. Known, readable indexes and articles show
their signed title and summary without reference labels, coordinates, pins, or
revision identifiers; an untitled or sensitive index uses the corresponding
generic label. Unresolved or restricted references retain their reference
details. Nested indexes have a
Bookshelf detail link and an explicit lazy disclosure using
`/bookshelf/index/{eventId}/toc`, never the owner-only Reading Nook endpoints.
When the signed index has exactly one kind `30023` content occurrence and at
least one kind `30040` occurrence, with no other or malformed content
addresses, Bookshelf separates that article reference above an Indexes section.
This also applies inside nested Bookshelf index disclosures. The featured
reference appears on each page, with at most 49 index occurrences below it,
so the 50-occurrence limit remains intact even when the article occurs later in
the signed tags. Non-content tags do not affect the split. Original source
positions, remaining index order, duplicates, unresolved references, raw pins,
and full coordinates are preserved in the underlying occurrences; an invalid
pin stays visible as invalid.
Other TOCs, including Reading Nook, retain their original ordering and 50-row
pages. Exact pins never fall back to latest or a different author.

Every page/fragment allows only locally stored public kind `30040` events,
checking hidden coordinates and author suppression before exposing source data.
Signed fragment ancestry is also
re-authorized on each request. Author metadata is read locally. Article references use the same local Article projection lookup as Reading Nook,
including articles imported without an Event row. The visible page batches
coordinate and exact-pin lookups and applies the existing entitlement, scope,
sensitivity, author, mute, hidden-coordinate, and deletion checks. Missing,
restricted, invalid and cold pinned occurrences stay visible without exposing
article metadata; exact pins never fall back to another revision. Available
articles have a lazy disclosure backed by the public
`/bookshelf/index/{eventId}/toc/{position}/article-preview` endpoint. That
endpoint rechecks the source, signed traversal and target access, verifies the
signed article before loading its body, and converts Markdown locally only when
opened. Conversion failures fall back to escaped source. No relay or profile
fetch, draft lookup, or write occurs.
Sensitive preview metadata stays
gated by the shared preview/TOC primitives. Responses are private/no-store.
Nested state uses the existing HMAC traversal signer, occurrence-specific
frame IDs, path-local cycle detection, six-level depth limit, and 50-row
pagination. The expansion rollback flag hides lazy controls and disables the
nested fragment endpoint, not the navigable detail pages. Local misses remain
unavailable; this viewer does not add remote discovery or a new book reader.

The Bookshelf landing page mounts the configured featured preview in its own
viewport-loaded `/bookshelf/featured/preview` frame. Active searches display
search results without the featured request. The full featured directory is
available at `/bookshelf/featured` and retains exact-revision pagination.

## Ordered directory disclosure

My Books also has a separate native disclosure for the raw signed directory's
`a` and `e` reference occurrences. It does not replace the existing book cards,
Open/Remove actions, directory editing, or the page's normal refresh and
resolution behavior.

The lazy frame loads `/bookshelf/my-books/references`. Its first request selects
the current owner's latest locally stored kind
`30045` event with `d=my-book-collection` (newest timestamp, lowest event ID on
ties). Pagination carries that exact source event ID and displays at most 50
ordered occurrences, preserving source positions, duplicates, malformed entries,
coordinates, exact `e` IDs, and NKBIP-04 `a`-tag version pins. The fourth slot of
an `e` tag is not interpreted as a version pin.

Each fragment requires `ROLE_USER`, rechecks the owner, source kind and signed
directory identifier, author suppression, hidden coordinate, and NIP-09 deletion,
and returns `Cache-Control: private, no-store`. Without a local signed directory
the disclosure shows an empty state; no synthetic event is created. If the
directory or its target checks fail, the response retains the Turbo frame and
shows a retry message; the server logs the underlying error.

This view uses `BookshelfReferencePage`, `EventWorkspaceSourceAdapter`, and the
shared presentation factory. It never uses the bundle's normalized/deduplicated
editable tags as the ordered source. Visible targets now use the same
`TargetPreviewResolver` and escaped, non-clickable metadata partial as
[Reading Nook bookmarks](reading-nook.md#shared-local-target-previews).
The target query is bounded to this page, preserves exact `e` IDs and directory
`a[3]` pins, and selects latest unpinned `a` revisions with a lowest-ID tie-break.
For kind `30040` books it also queries the Books index for exact event IDs and
current coordinates, comparing indexed and local revisions. Missing or
mismatched pins never fall back to latest.

Target author suppression, NIP-09 deletion, hidden coordinates, and strict
reader mutes are batch-checked for local and indexed books. Any event kind can
expose kind and a bounded title; sensitive titles are hidden. Missing,
restricted, and failed index lookups have distinct states. No Article projection
is required, and no body or media is included in the preview.

The fragment uses the Books API's index services and falls back to local hits
when the index is unavailable. It does not fetch from relays, convert bodies,
persist events, or dispatch async work. The Load link also works without JavaScript.
Nested-directory traversal and book-content rendering remain out of scope.

## Configuration

The My Books lookup does not use a relay fallback. The continuous reader can
request missing visible entries from relays through the reader's browser.

## Limitations

- The saved directory reflects the most recent local publish or sync. An unavailable publication source leaves the directory intact, and successfully resolved cards remain visible.

## Related NIPs / NKBIPs

- [NKBIP-04](../NKBIP/04.md) — kind `30045` filesystem directory event used for My Books.
# Browser retrieval of missing entries

When a reader opens a book or blog, missing visible references are searched from the browser in a bounded queue. Retrieved events are displayed inline and supported events are submitted to the local event enrichment API. Nested indexes are opened inline after they have been stored. Relay searches can fail or require authentication, and a missing entry retains its fetch control for retry. The Books Elasticsearch index is not updated by this process.

After storage, non-index entries are rendered from a signed, read-only reader
fragment. The server follows the original index occurrence and rechecks its
visibility and any pinned event ID. Custom NIPs use Markdown, chapters use the
reader's AsciiDoc conversion, and articles use their existing Markdown
projection. The author display uses locally available profile metadata, with a
shortened npub as its fallback. A failed fragment leaves the retry control in
place rather than displaying unformatted content. Custom NIP fragments use the
converter's link-only mode, which escapes raw HTML and renders images as links.

