# Publication chapter loading

Publication indexes (`kind 30040`) reference chapter events (`kind 30041`) with `a` tags. Chapter rendering is DB-first: magazine pages resolve those coordinates from the local `event` table and render fetched chapters immediately.

The standalone chapter reader checks local data and the read-only Books API
before displaying a missing state. It does not populate the Books cache or
fetch from relays on page loads, and body conversion uses local rendering.
The legacy `/api/fetch-chapter`
endpoint does not queue unknown targets: it lacks an authorized source and a
worker-side scope check. A safe explicit fetch action is still needed. Some
magazine chapter and category wiki misses likewise do not queue fetches on
page load. Missing wiki references remain visible. Rich embedded content may
still independently trigger relay work.

Magazine front-article, chapter, wiki and category-article author metadata
reads use local profiles or abbreviated-npub defaults without scheduling
profile refreshes. The front article must match the author in the signed
coordinate, including kind and slug; an unrelated article with the same slug
is not a substitute. The public front frame does not render draft coordinates.
When body conversion is needed for these pages or the continuous reader, it
uses the local-rendering mode. Existing processed or cached HTML can still be
read, but newly converted request-time chapter and article HTML is not stored
in the shared cache. Template components, deferred embeds and their client-side
actions remain separate paths and are not covered by this conversion boundary.

The magazine GET routes read existing index, chapter-frame, category-preview,
manifest and body caches without populating them on misses. They construct the
response from local database rows instead; an absent magazine index is `null`,
not an HTTP response masquerading as an index. Legacy cached missing responses
are ignored by local reads. Category pages may still display locally stored
children when their magazine index is absent, using the requested magazine slug
as a title fallback. The magazine chapter route may use an already-cached Books
chapter for the exact coordinate, but does not contact the Books API or write
its cache on a page read. The separate Books lookup API and background consumers
retain their normal fetching and caching behavior. Magazine hero category links
read their titles locally without a process-wide title cache. Existing shared cached
frames, manifests and processed HTML are still consumed as-is; this change
does not invalidate them or audit their access rules.

Existing publications can be healed with:

```bash
docker compose exec php bin/console magazines:backfill-chapters
```

Use `--dry-run` to preview missing chapter fetches before queueing them.
