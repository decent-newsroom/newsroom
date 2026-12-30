# What is a relay?

A reader opens a newly published essay on a laptop. On a phone, a search by the same author and title returns nothing. One possible explanation lies in the choice of servers the two applications consulted.

A Nostr *relay* is a server that receives signed messages, called events, and supplies them to applications that request them. An application that communicates with a relay is called a *client*. Each relay has its own collection of events and its own rules for accepting, retaining and supplying them.

## Following a request

Suppose the author sends the essay to two relays. The first accepts it. The second requires registration and declines it. A client that queries only the second relay may find the author's earlier work and miss the new essay entirely.

The basic protocol specification, Nostr Implementation Possibility 01 (NIP-01), lets a client open a *subscription*. This is a request that can remain active as new events arrive. It carries a filter describing the events the client wants. For example, a reading application can ask for long-form articles by one author published since the beginning of May.

The relay returns matching events it can supply from storage and signals when it has finished that part of the search. If the client keeps the subscription open, the relay can continue to send new matches. A single request can thus populate a feed on screen and keep it current while the reader watches.

## Choosing where to look

An author can publish a list of relays using the convention described in NIP-65. The terms *read* and *write* in that list refer to the author's use of each relay.

A write relay is a likely place to find articles by the author. A read relay is where the author generally looks for messages that mention them. An entry without either marker serves both purposes. A reader looking for the essay therefore has a reason to try the author's **write** relays.

## Interpreting an empty result

Decent Newsroom can display articles it has already indexed locally. In the version under development, when the application offers **Fetch** for a missing public article, the reader can ask the browser to search a limited set of relays. It uses the author's locally stored relay list when available. Otherwise, it asks a profile relay for that list before looking for the article on the author's write relays and any relays suggested by the article's address.

A completed search with no matches and an interrupted connection provide different evidence. In the first case, the relay returned no event matching the request. In the second, the reader may never have received a complete answer. A useful report of a missing article includes its address, the relays consulted if known, and which of these outcomes the reader observed.
