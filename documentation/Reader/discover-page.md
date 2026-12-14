# Discover Page

**Historical tab layout:** `/discover` now redirects to the single home stream.
See [Unified discovery and author streams](home-feed-logged-in.md) for current
behavior. The source categories below remain available without tab navigation.

The former Discover page provided article search, topic navigation, and three
discovery tabs. The home page now restores its compact topic and personal
interest shortcuts.

| Tab | Data source |
|---|---|
| Recent | Lazy Turbo Frame from `/discover/tab/recent`; Shared home article lookup with a Redis view and a bounded PostgreSQL fallback |
| Highlights | `HighlightFeedService::loadLatestHighlights(200)`; the same Redis-first source as `/highlights` |
| Featured writers | Shared `/featured-articles` feed for users with `ROLE_FEATURED_WRITER` |

Recent articles exclude incomplete records, authors without a locally persisted
kind-0 metadata event, configured exclusions, bots, and the viewer's muted
authors. This eligibility check is local-only: Discover does not request or
enqueue profile metadata for an author missing from the local database. Once
normal event ingestion has stored that author's metadata event, their eligible
articles can appear on a subsequent feed rebuild. `app:cache-latest-articles`
rebuilds the Redis view every 15 minutes. The Recent frame uses the bylines
in that view and falls back to up to 50 local candidates when the view has no
usable articles. Its response is private and marked `no-store`.

The home search form submits to `app_search_index` and uses
`search--nostr-redirect` to recognize Nostr identifiers. Its topic links come
from `ForumTopics::TOPICS`; signed-in readers also get links to their locally
available interests and named interest sets.

`content--discover-tabs` switches the existing panels and remembers the choice in
`localStorage.discover-tab`. A removed or unknown saved tab falls back to
`articles`, the internal name for Recent. The old Activity and Editorial panels
are no longer part of this page.

## Key files

- `src/Controller/DefaultController.php` - page and Recent frame endpoint
- `templates/pages/discover.html.twig` - search, navigation, and panels
- `templates/discover/tabs/_recent.html.twig` - article list frame
- `assets/controllers/content/discover_tabs_controller.js` - tab selection
- `assets/styles/04-pages/discover.css` - page styles

See [highlights](highlights.md), [featured writers](../Newsroom/featured-writers.md),
and [search](../Newsroom/search.md) for those features.
