# Local page reads

Newsroom serves Nostr content from PostgreSQL, Redis, Elasticsearch, and the instance relay. A missing event can leave a section empty, keep a signed reference visible as unavailable, or show the existing unavailable page. Page reads accept the state of the local sources at request time.

| Surface | Read path |
|---|---|
| Bookshelf search and featured book metadata | The application's configured Books Elasticsearch index. Featured directory events come from PostgreSQL. |
| My Books | The signed directory comes from PostgreSQL. Each page resolves its targets in the Books index and looks up remaining targets in PostgreSQL. |
| Continuous Bookshelf reader | Existing reader cache, PostgreSQL, and the Books index. Exact event IDs and signed version pins stay bound to the requested revision. |
| Standalone chapter and chapter previews | PostgreSQL, existing chapter cache, then the Books index. The parent publication frame checks PostgreSQL, then the Books index. |
| Tip dialog and payment-target settings | The latest stored kind 10133 event in PostgreSQL. The Tip dialog also uses available kind 0 zap metadata. |
| Login relay preferences | Redis or the persisted relay list. The existing background login sync acquires relay data independently. |
| Hosted publication appearance settings | Local publication settings and locally stored events. Appearance changes are picked up when settings are read on the next request. |

The web Bookshelf uses `BOOKS_ELASTICSEARCH_INDEX` through the same Elasticsearch client as the Books API. A deployment that previously relied on a remote Books API or Mercury can show fewer titles until the relevant events reach its configured index or database. The Bookshelf route names used by existing links resolve to the Newsroom controllers.

The chapter fetch worker uses the same Books index after a PostgreSQL miss. It caches exact index hits for chapter readers and continues with its existing relay ingestion on an index miss. The public Books API serves clients from the configured Elasticsearch index.

Existing worker and scheduled ingestion, signed publishing, and reader-initiated discovery still provide acquisition and delivery paths. In particular, a reader can explicitly fetch a missing event from browser-connected relays where the page offers that action.

Opening a profile with no locally available metadata requests a throttled background refresh for that author. The profile header checks briefly for the result and updates when it arrives. Instance-suppressed authors and authors on the signed-in reader's local mute list are excluded. Other profile content remains a local read; relay failures and profiles without metadata can leave the fallback visible.

- [Bookshelf reader and directory resolution](../Reader/bookshelf-local-fallback.md)
- [Event fetching and browser index enrichment](../Reader/async-event-fetch.md)
- [Payment targets](../Business/payment-targets.md)
