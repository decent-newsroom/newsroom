# Unfold Reader Interactions

Reader interactions cover public comments and replies, positive likes, and
generic reposts on hosted publications. Articles (`30023`), chapters (`30041`),
wiki entries (`30818`), and community specifications (`30817`) use the same
interaction identity: their exact Nostr coordinate.

The `default` and `docs` themes share the reader UI and signing service. This
feature does not add statistics, owner analytics, bookmarks, highlights, undo
actions, comment editing/deletion, or gated-content interactions.

## Reader Flow

Existing discussions load from local storage without synchronous relay requests.
Further discussion pages are loaded explicitly. Missing profile information
uses local defaults without scheduling profile refreshes. Discussion, own-state,
and delivery-status GETs never schedule relay refreshes or delivery retries;
discussion responses report `refresh_status: local`, not a queued refresh.
Opening a hosted home, category, about, or post page also resolves publication
events and referenced content locally, including cache misses and local cache
revalidation. Missing content remains unavailable until independently ingested.
Markdown rendering uses the host converter's local-only mode for embedded
references and profiles.
Pages contain at most 100 items. Historical revision matching is capped at 40
revisions; discussions and interaction queries exceeding 10,000 candidates
report unavailability instead of silently truncating counts or losing pages.

Readers log in before writing and approve a Nostr signer for the publication's
origin. They do not need to own the publication or have administrator privileges.
The signer account must match the authenticated account.

Comments are plaintext. Reply moves the existing composer directly below the
selected comment, before its child replies, and focuses the input. It scrolls
into view only when necessary. A reply previews its parent and retains the
original content as the thread root. Cancelling returns the composer above the
thread without discarding the draft. Switching parents and refreshing or loading
more comments preserve the same input and draft; background refreshes do not
steal focus or scroll the page. A missing reply parent blocks submission with an
explanation until the reader cancels or selects another parent.
Likes are positive-only; an active `Liked` button does not undo an event.
Reposts publish directly and `Reposted` is likewise an active state, not a
deletion toggle.

Signed payloads are saved before the HTTP publish request. A transport retry
reuses the same event ID and signature, rather than signing a duplicate event.
Locally accepted interactions remain visible while relay delivery is pending.

## Discussion Feedback And Layout

Discussion feedback is contextual: initial and additional-page loading messages
appear with the thread, comment signing and delivery messages appear with the
composer, and like/repost feedback appears with those actions. Interaction-wide
failures remain visible below the discussion header. Every status uses a polite
live region, and successful requests clear their loading message.

Both bundled themes use compact, neutral, flat buttons with light typography
and visible keyboard focus. Article Zap sits beside Like and Repost, retaining
its recipient and split-payment behavior; publication footer support remains
separate. Comments and Zap entries use padded, neutral background cards without
borders. Replies retain indentation and alternate light surfaces instead of
divider lines. Author avatars are circular; cards and controls keep square
corners and no shadows, and empty notices do not reserve space.

Empty input reports "Write something before posting." Only oversized input
shows the separate length error. Both client and server enforce the same
4,000 UTF-8 byte limit, including multibyte characters, for comments and replies.

## Protocol And Access

| Action | Kind | Identity |
|---|---|---|
| Comment/reply | `1111` | NIP-22 uppercase root tags and lowercase parent tags |
| Positive like | `7` | NIP-25 coordinate, revision, author, and source kind |
| Generic repost | `16` | NIP-18 original event ID, coordinate, author, and source kind |

Kind `6` is reserved for reposting kind-1 notes and is not used for these content
types. Generic reposts reference the signed original through their `e`, `a`,
`p`, and `k` tags and keep their content empty. Interaction reference tags use
the configured public project relay URL, never an internal Docker relay address.

Every read and write checks the current signed publication tree. A coordinate
must identify a supported public leaf of the current host's publication.
Root/child/content scope tags, removed membership, foreign reply parents,
conflicting references, and signer/session mismatches are rejected.
The identifier's case, significant whitespace, Unicode, colons, and slashes
are retained. Article projections are valid local content sources; an extra
Event row is not assumed to exist.

An unavailable original signature/revision or usable relay hint disables
reposting with an explanation instead of triggering an inline network request.

## Integration

The package owns interaction policy, DTOs, controllers, routes, and themes.
Host adapters provide local Article/Event reads, account identity, profile
metadata, browser signing bootstrap, persistence, relay selection, and delivery.
The bundle has no dependency on the host application's `App` namespace.

The hosted route collection precedes the publication catch-all:

| Method | Path | Purpose |
|---|---|---|
| GET | `/unfold/api/interactions` | Local paginated discussion and public action counts |
| GET | `/unfold/api/interactions/me` | Private reader state and coordinate/account-scoped CSRF token |
| POST | `/unfold/api/interactions/prepare` | Validated unsigned reader event |
| POST | `/unfold/api/interactions/publish` | Verify, accept locally, and queue delivery |
| GET | `/unfold/api/interactions/status` | Private event-specific delivery state |
| POST | `/unfold/api/interactions/retry` | Retry the stored event, not a new signature |

Coordinates are query/body values rather than path segments. Writes enforce
CSRF, origin, reader identity, timestamp and payload limits. The signed-write
request ceiling is 1,000,000 bytes; comments are limited to 4,000 UTF-8 bytes.
The Redis-backed reader write limit is 60 requests per minute per account.

Own state, CSRF tokens, drafts, and delivery state never appear in public
content HTML or shared caches. Interaction API requests are not counted as
additional publication page visits.

## Signing And Login

The host's minimal `unfold-reader-bootstrap` AssetMapper entrypoint registers the
existing signer modal without loading the whole main application layout.
It uses the shared `signer_manager.js` for NIP-07 and NIP-46 signing.
NIP-07 approval and browser storage remain origin-specific.

When the configured session cookie can be shared with publication subdomains,
reader login uses the main domain. With host-only cookies, login stays on the
publication host. `unfold_reader_return` accepts only canonical content paths
on registered publication hosts; the existing owner-admin continuation remains
separate and retains its ownership checks.

## Delivery And Operations

Local acceptance and relay acceptance are different outcomes:

| Status | Meaning |
|---|---|
| `queued` | Accepted locally; asynchronous relay delivery is pending |
| `published` | Selected relays accepted the event |
| `partial` | At least one relay accepted it, but delivery is incomplete |
| `failed` | Relay delivery failed or the current target no longer allows it |

The durable outbox and recovery command retain accepted events across queue
outages. Workers use bounded attempts and actual relay acknowledgement results;
they must recheck current publication membership and public access before sending.
Duplicate HTTP requests, worker retries, and relay ingestion do not create
duplicate local events or inflate distinct-reader counts.
Recovery messages carry their dispatch reservation so the worker can transfer
it to a delivery lease instead of rejecting its own recovered job. Expired
workers cannot overwrite a newer worker's result; duplicate envelopes cannot
bypass relay backoff. Target or interaction tombstones fail closed.

Deploy the additive outbox migration together with the code. The PHP/cron and
Messenger worker containers need the updated command/handler definitions.
The migration is `DoctrineMigrations\Version20261003170000`. Recovery runs once
per minute through `app:dispatch-reader-interactions`; it can also be invoked
explicitly:

```bash
docker compose exec php bin/console app:dispatch-reader-interactions
```

`PublishReaderInteractionMessage` uses `async_low_priority`;
`RefreshReaderInteractionsMessage` uses `async`, but ordinary page and API reads
no longer dispatch it. The refresh adapter remains available to explicit
background callers, coordinated by a PostgreSQL advisory lock and a short cache
reservation released on queue-dispatch failure. Signed publish/retry and
explicit publication mutations retain their existing relay delivery/refresh
behavior; they are not made local-only.
Restart the `worker` service for the new handler definitions and the `cron`
service to install the updated crontab when deploying.

Compile the updated AssetMapper assets inside Docker:

```bash
docker compose exec php bin/console asset-map:compile
```

Relay selection uses existing cached/database user and content-author relay
lists plus configured relay infrastructure, not a new global list or a
speculative paid-content home relay.

The hosted `EventReadGatewayAdapter` implements `LocalEventReadGatewayInterface`.
`SiteConfigLoader` and `ContentProvider` prefer that contract for render-time
lookups; legacy external hosts providing only `EventReadGatewayInterface` retain
their own gateway behavior. The general gateway remains network-capable for
explicit administrative mutations and is not changed by this read-only slice.

The dependency-free JavaScript state regressions can be run in a read-only
Docker Node runtime (no npm installation or application bundling):

```bash
docker run --rm --network none -v "${PWD}:/app:ro" -w /app node:22-alpine node --experimental-vm-modules --test tests/JavaScript/unfold-reader-interactions.test.mjs
```

The opt-in PostgreSQL lease check uses an outer transaction and rolls back every
inserted row without enqueueing or broadcasting events:

```bash
docker compose exec -e RUN_UNFOLD_OUTBOX_DB_TESTS=1 php php bin/phpunit tests/Unfold/InteractionOutboxDatabaseTest.php
```

## Docs-Theme Zap Dialog Styling

The docs-theme zap dialog now has complete external styling for amount
selection, split-payment navigation, QR and invoice display, copy/open-wallet
controls, loading/error/success states, keyboard focus, and narrow screens.
Payment and signing behavior remains in the shared zap handler. The theme uses
its existing documentation tokens and keeps the no-shadow, no-shading, and
no-rounded-edge visual rules.
