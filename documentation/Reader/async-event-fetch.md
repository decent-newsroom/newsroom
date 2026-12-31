# Event fetching and browser index enrichment

Event, article and standalone chapter pages first look for locally stored events
and projections. On an eligible local miss, the reader can select **Fetch** to
search relays from the browser. In embeds, bookmarks and cards, the verified
event replaces the missing prompt in that same spot. The surrounding page,
scroll position and URL stay in place. If the relays return no matching event,
the reader can retry from the same prompt.

Cards and exact bookmarks recheck local availability and access when the reader
selects **Fetch**. A deferred embed receives its button from the local preview
endpoint after that endpoint checks the reference. Both paths use the original
event ID or address and its relay hints.

Public article URLs with a known author and identifier show the action on the
404 page. NIP-19 article links carry relay hints into that page. Magazine article
links can reach the same page when their category identifies the public article.
An article slug by itself cannot identify a Nostr event.

When the author is known, the browser checks the server's local copy of their
[NIP-65 relay list](../NIP/65.md), including a newer locally stored signed
kind `10002` event when one is available and verifies successfully. If none is stored, the browser queries
`wss://profiles.nostr1.com` for the author's newest verified kind `10002`
event. It searches up to four distinct public `wss://` relays, taking the
author's write or unmarked relays first and then address hints. Read-only
entries are skipped. The same selection applies to all supported kinds and to
exact IDs when their author is known; exact IDs are still matched exactly.
If no usable hint or author relay is available, the project relay is used.
An ID without an author uses its hints or the project relay. Discovery and
content requests share a two-prompt authentication limit and stop when the
reader leaves the page. A missing list or relays that no longer hold the event
can still leave the search empty.

Reading Nook missing article, index, and chapter TOC occurrences reuse this
browser fetcher through an explicit Fetch button. A local-only preparation GET
rechecks the owned source, signed nested path, and target policies before
providing the lookup identity. Exact pins must also match their source coordinate
before preview or enrichment. Page loads and collection expansion remain local;
successful enrichment can be used by later local reads without an automatic reload.

Separately, after the Reading Nook inventory renders, the browser searches the
signed-in author's write relays for collection, drive and directory kinds from
the last 30 days. It contacts at most four relays, accepts at most 50 events per
relay, verifies authors and signatures, and submits at most 20 newest distinct
collection identities to the enrichment endpoint. The lookup runs at most once
per account per tab every 15 minutes, does not prompt for relay AUTH, and is
cancelled when the page is left. A successful new save displays a refresh action;
duplicate, suppressed and failed uploads do not change the inventory by themselves.
These bounds and unavailable relays mean the search can miss older or additional
collections. If no stored relay list exists, the normal profile-relay discovery
is used; if no write relays are found, no collection relay request is made.

## Browser discovery and opportunistic enrichment

The browser verifies the signed relay event and its requested identity before
displaying the preview. Exact `note` and `nevent` requests remain exact:
a different revision is not a substitute. An `naddr` requests the matching
kind, author and identifier, selecting the newest returned version within the
bounded search, not claiming globally latest knowledge.

Display does not depend on database persistence. After presenting the result,
the browser independently posts its signed envelope to
`POST /api/events/enrich`. A failed upload does not remove the preview or turn
the user's successful relay lookup into a fetch failure. There is no automatic
page reload, fetch outbox, durable browser delivery queue, or background
server-side relay fetch for this action.

The upload endpoint bounds request size and batch count, rate-limits ingestion,
and requires a same-site CSRF token. It independently verifies event signatures
and IDs, accepts only the supported-kind allowlist, and reuses the existing
ingestion rules, including author suppression and deletion tombstones.
Duplicates do not create extra event rows. The upload is index enrichment, not
proof that a relay published or acknowledged an event. No new scope or
entitlement framework is introduced.

Uploads use `{"events": [<signed event>, ...]}` with the
`X-CSRF-TOKEN` header for `browser_event_enrichment`; anonymous browser sessions
are supported. The maximum body is 1 MiB and the maximum batch is 20 events.
Responses contain a `results` array with per-event `id` and `status` values:
`saved`, `duplicate`, `invalid`, `unsupported`, `suppressed`, `not_stored`, or
`failed`. A `saved` result means the raw event has been synchronously flushed.
Graph and Article projection are best effort; additional `graph`/`article`
fields report their outcome where applicable. Article conversion uses local
rendering rather than fetching referenced events or refreshing profiles.

The allowlist covers supported public `KindsEnum` values, excluding deletion
requests (`5`), HTTP authentication (`27235`), drafts (`30024`) and arbitrary
application data (`30078`). NIP-42 authentication events are never uploaded.
Protected kind `30023` articles can be previewed from a relay but are excluded
from browser enrichment because the upload cannot establish trusted relay
provenance for Essayist access. Requests are throttled to one per client IP per
second. A Redis throttle failure is logged and the best-effort upload proceeds.

Relay connections, verification and waiting are moved to the browser; database
and projection work still happen on the server. Fetching is user-triggered in
the surfaces described above, and automatic for missing Bookshelf reader
entries. It is bounded and cancelled when its controller disconnects. NIP-42 challenges use
the existing browser signer; private keys are never posted with events. A
browser relay connection reveals the client's IP and request to that relay.
No-result status means only that this bounded search returned no matching
verified event. Closing the tab can interrupt discovery or the optional upload.

Ordinary relay connections and reads time out after fifteen seconds. If a relay
requires NIP-42 authentication, a separate two-minute deadline allows remote
signer reconnection and user approval, including the relay's AUTH acknowledgement.
Repeated challenges do not extend that deadline. A successful AUTH acknowledgement
starts a fresh fifteen-second read timeout. Disconnect still cancels the lookup;
late signer results cannot send AUTH on a completed connection.

Short text notes show the note body and its NIP-92 images. A tagged image URL
in the text becomes an image at that position. Image attachments that appear
only in the tags follow the text. Once a note is stored, the browser requests
the Twig card for that exact event, including its locally available author
byline. The immediate preview stays readable if indexing or that request fails.

Existing local policy denials do not become Fetch actions. A genuinely missing
event's author and tags are not known to the server before browser discovery:
the direct relay preview is therefore not a server-side suppression decision.
The server still applies suppression and tombstones before accepting the event
into its index. Signed warning evidence is hidden behind an explicit reveal
control in the browser preview.

## Passive profile metadata

Profile bylines rendered by `UserFromNpub` use cached or stored metadata and
never schedule a refresh, including when legacy callers supply a relay hint or
request refresh-on-miss. Deferred highlight cards also use local metadata for
all viewers; their body rendering does not load remote embeds during conversion.
Missing metadata is displayed using the existing default profile.

## Existing server-side acquisition

`FetchEventFromRelaysMessage` and `FetchEventFromRelaysHandler` remain in use by
other acquisition paths. The handler reports relay lookup or persistence and
projection failures as `error` rather than `not_found` or `found`. If an event
was stored but its article projection failed, a later fetch job retries the
projection from the local event. A `not_found` result means the attempted relay
search returned no event; it is not proof that the event does not exist.

The handler uses `EventLookupKey` for lookup identifiers and publishes status
to `/event-fetch/{lookupKey}` on Mercure. Callers must still enforce their own
identity, access, and scope requirements before scheduling a fetch; this
handler is not a general authorization boundary for arbitrary event links.

## Passive content rendering

The shared `Atoms:Content` component converts notes, comments, captions and
other event bodies in local-rendering mode. Embedded Nostr references may be
resolved by the local preview endpoint, but rendering does not start profile
refreshes or relay acquisition.
