# Async event fetching

The event routes for `note`, `nevent`, and `naddr` resolve locally stored events
and projections. A local miss is shown as unavailable locally; loading the
page does not query relays or queue a fetch. Article naddr URLs redirect to the
event route. There is currently no explicit fetch action on these event pages.
Other routes and components may still initiate relay work.

Profile bylines rendered by `UserFromNpub` use cached or stored metadata and
never schedule a refresh, including when legacy callers supply a relay hint or
request refresh-on-miss. Deferred highlight cards also use local metadata for
all viewers; their body rendering does not load remote embeds during conversion.
Missing metadata is displayed using the existing default profile.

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
# Passive content rendering

The shared `Atoms:Content` component converts notes, comments, captions and
other event bodies in local-rendering mode. Embedded Nostr references may be
resolved by the local preview endpoint, but rendering does not start profile
refreshes or relay acquisition.
