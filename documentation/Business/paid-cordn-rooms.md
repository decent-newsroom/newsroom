# Paid Cordn rooms

Newsroom provides the merchant and admission backend for free and one-time, satoshi-denominated room listings. Funds for paid rooms go directly to the merchant's Lightning wallet. Settlement and the administrator's manual Staircase decision are separate states. A payment does not prevent moderation or guarantee membership.

## Merchant flow

The marketplace at `/chatrooms` lists active rooms stored in Newsroom and is intentionally not added to the main sidebar. A buyer can join a free room or create and pay a paid admission directly from the page. Payment is settled through the existing reconciliation API; the Cordn reference is shown only after access is verified.

At `/paid-rooms`, a signed-in merchant enters a room title, Cordn group reference and room terms, and creates a kind 30402 listing draft. The room coordinate identifier is derived automatically from the title and suffixed when needed to remain unique. A price of zero creates a free listing without a wallet. Free listings include `['cordn', '<group reference>']` as a public application-specific tag; anyone with the listing can see and share the reference. The tag is an application convention, not a standardized NIP-99 field. The `checkout` tag of a free listing points to the authenticated reference endpoint below. An administrator still decides whether to approve a join request. Free requests do not create an admission record or a purchase receipt.

For paid listings, the merchant first connects an NWC URI. The merchant's browser signs the event; Newsroom validates the owner signature, coordinate, price, tags and checkout URL before relay publication. The reference and NWC URI are not included in paid listings. The merchant marks paid applicants approved or rejected only after handling the join request in Staircase. A reference published in a free listing remains public even if the room later changes price or the listing is removed.

Use a wallet grant restricted to `make_invoice` and `lookup_invoice`. The capability event confirms that a wallet supports those methods; it cannot prove the connection has no spending permissions. The merchant must enforce that restriction in their wallet. The current merchant UI does not replace an existing wallet connection.

## Client API

The listing's `checkout` tag contains `https://<host>/api/admissions?room=<id>`. A client signs a fresh NIP-98 kind 27235 event for every request. It must include the exact URL (including the query string) and HTTP method; a request with a body must include a `payload` tag with its SHA-256 hash. The server verifies the event and atomically consumes its ID in Redis. Redis failure rejects authentication. Clients should add a unique tag to each event to avoid producing the same event ID on rapid requests.

* `POST /api/admissions?room=<id>` creates or restores the buyer's current paid attempt. Use an empty body. A free room returns 409 and its `reference_endpoint` instead of creating an invoice.
* `GET /api/admissions/<id>` returns one attempt, only to its buyer.
* `GET /api/admissions` returns the buyer's attempts, including pending attempts for recovery.
* `GET /api/rooms/<id>/cordn` returns `group_reference`, `listing_coordinate` and `access` (`free` or `paid`) for an active free room or a buyer with a settled admission. Paid buyers can restore access even if a room is inactive. An unauthenticated request receives 401; missing rooms and unpaid access receive 404. This endpoint uses NIP-98 and `Cache-Control: private, no-store`. The reference may be a raw Cordn reference or the link supplied by the owner; Newsroom does not construct an unverified Staircase deep link.

Responses are private and non-cacheable. Fields include `id`, `listing_coordinate`, `price_sats`, `admission_terms`, `payment_status`, `fulfilment_status`, `invoice`, `expires_at` and `settled_at`. `group_reference` is returned only after verified settlement, including late-settled attempts. Invoice strings are omitted once expired or when another attempt for that room has settled. Bookshelf must treat the Cordn reference as private and use the same Nostr identity in Staircase. The native Staircase handoff format has not been verified by an end-to-end app test, so the API returns the merchant-supplied reference without constructing a deep link.

Payment statuses are `creating`, `pending`, `expired`, `failed`, `settled` and `duplicate_settled`; fulfilment is `awaiting`, `approved` or `rejected`. A late payment can be `duplicate_settled` even while another attempt is pending. Both settled states represent payment, not confirmed membership.

## Storage and reconciliation

`MerchantWallet` stores authenticated ciphertext; `PaidRoom` stores the private reference; and each `RoomAdmission` stores a price and encrypted wallet snapshot with its invoice attempt. PostgreSQL enforces unique payment hashes and a single active purchase attempt per room and buyer. Checkout commits the attempt before sending a NWC request, and subsequent requests restore it. A scheduled command checks merchant wallets and only grants access when the returned payment hash, incoming amount and settled state match the recorded attempt. Expired attempts remain eligible for reconciliation so late settlement is recorded.

Only a wallet-reported `expired` state permits a replacement invoice. Wallets that continue reporting `pending` after expiry require investigation before retrying. If the invoice-creation response is lost, the attempt remains `creating`: the required NWC methods do not provide an idempotency key or a way to recover an unknown invoice hash. The system does not automatically issue a second invoice in this ambiguous state. Operator and merchant investigation is required. Likewise, an invoice already delivered to a buyer cannot be recalled by these NWC methods; a late settlement and a previously issued replacement can both be paid. No automatic refund is performed.

The paid admission queues a signed receipt wrapped with NIP-59. The encrypted wrapper is stored before delivery and retried through Messenger using the buyer's discovered read relays. When no receipt signing key is available, receipt delivery is deferred without blocking the paid admission or Cordn API reveal; delivery remains pending when only recipient relay resolution is unavailable. The receipt contains no group reference.

## Configuration and deployment

Configure the same values for the web and cron services, and the signing key for the Messenger worker:

| Variable | Purpose |
| --- | --- |
| `NWC_CREDENTIAL_KEY` | Base64-encoded random 32-byte encryption key. Back it up securely; changing it makes stored wallet connections unreadable. |
| `APP_PAID_ROOM_RECEIPT_SIGNING_KEY` | Optional stable Newsroom Nostr private key, hex or nsec, used by the worker to sign private receipts. Admission access through `/api/admissions` and `/api/rooms/<id>/cordn` does not depend on this key. When omitted, receipt delivery is marked deferred and may be enabled later. |

Wallet connections require a valid credential key and one `wss` relay hostname per connection. Newsroom resolves the relay hostname for each connection, rejects private or special-use addresses, connects to the validated addresses with TLS hostname verification, and does not follow redirects. NWC relay NIP-42 authentication is not supported. Wallets must advertise the two methods, support NIP-44 or NIP-04, and return a future invoice expiration. Newsroom checks the signed NWC response's amount and hash but does not independently decode the BOLT11 invoice; the connected wallet is trusted to provide a matching invoice. Configure trusted proxies and hosts so NIP-98 verifies the external URL correctly. Apply the reviewed Doctrine migration during deployment, then restart the cron and Messenger services. The reconciliation and receipt dispatch jobs run once per minute; receipt retries are leased for five minutes.

The NWC transport and merchant flow have automated tests with simulated wallet responses. They have not been tested end to end against a live wallet or Staircase client.

## References

- [NIP-47: Nostr Wallet Connect](https://github.com/nostr-protocol/nips/blob/master/47.md)
- [NIP-59: Gift Wrap](https://github.com/nostr-protocol/nips/blob/master/59.md)
- [NIP-98: HTTP authentication](https://github.com/nostr-protocol/nips/blob/master/98.md)
- [NIP-99: classified listings](https://github.com/nostr-protocol/nips/blob/master/99.md)
