# Event fetching and browser index enrichment

The event routes for `note`, `nevent`, and `naddr` resolve locally stored events
and projections. A local miss is shown as unavailable locally; loading the
page does not query relays or queue a fetch. Article naddr URLs redirect to the
event route. A separate explicit Fetch action on a local miss connects to
relays from the browser, not the application server. Other routes and components
may still initiate relay work.

Reading Nook missing article, index, and chapter TOC occurrences reuse this
browser fetcher through an explicit Fetch button. A local-only preparation GET
rechecks the owned source, signed nested path, and target policies before
providing the lookup identity. Exact pins must also match their source coordinate
before preview or enrichment. Page loads and collection expansion remain local;
successful enrichment can be used by later local reads without an automatic reload.

## Browser discovery and opportunistic enrichment

The browser verifies the signed relay event and its requested identity before
displaying a text-only preview. Exact `note` and `nevent` requests remain exact:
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
Requests are throttled to one per client IP per second; a Redis throttle
failure is logged and the best-effort upload proceeds.

Relay connections, verification and waiting are moved to the browser; database
and projection work still happen on the server. Fetching is user-triggered,
bounded and cancelled when its controller disconnects. NIP-42 challenges use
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

The immediate preview is deliberately generic and text-only; it does not
duplicate the site's specialist article, chapter or media renderers, execute
event HTML, or recursively fetch references.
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
