# Comments

## Overview

Comments use Nostr kind 1111 events. They are fetched from relays, persisted to the database, and displayed on article pages and the generic event page (`/e/{nevent}`) via the `Comments` Twig Live Component.

## Architecture

| Component | File |
|-----------|------|
| Twig component | `src/Twig/Components/Organisms/Comments.php` |
| Comment form | `src/Twig/Components/Organisms/CommentForm.php` |
| Projector | `src/Service/CommentEventProjector.php` |
| Fetch handler | `src/MessageHandler/FetchCommentsHandler.php` |
| Stimulus controller | `assets/controllers/nostr/nostr_comment_controller.js` |
| Mercure updates | `assets/controllers/content/comments_mercure_controller.js` |

## Flow

1. Article page loads → `Comments` component reads comments and profile metadata locally.
2. No relay fetch is dispatched by mounting or reloading the component.
3. Persisted comments and updates from other ingestion or publishing paths can be shown via Mercure SSE.

An empty local result does not establish that no comments exist on relays.
The component labels this state accordingly and reports local read failures
separately. Remote-only comments require an independent ingestion or backfill
path; opening an article does not discover them.

## NIP-22 Tag Handling

The `Comments` component parses NIP-22 tags with correct case semantics:

| Tag | Case | Meaning | Usage |
|-----|------|---------|-------|
| `K` | upper | Root event kind | Always present (e.g. `30023` for articles) |
| `k` | lower | Parent item kind | `1111` when replying to another comment |
| `E`/`A`/`I` | upper | Root scope reference | Points to the article/event being commented on |
| `e`/`a`/`i` | lower | Parent item reference | Points to the parent comment (for threaded replies) |
| `P` | upper | Root author pubkey | The article author |
| `p` | lower | Parent author pubkey | The author of the comment being replied to |

### Reply metadata (threaded comments)

When `k` = `1111` (reply to a comment), the component:
1. Resolves lowercase `p`-tag pubkeys to display names via Redis profile cache
2. Shows "Replying to Name1, Name2" above the comment body
3. Looks up the parent comment via lowercase `e`-tag and displays a one-line preview

Top-level comments (where `k` = the article kind) do not show reply metadata since the parent is the article itself.

## Generic event page support

The generic event page at `/e/{nevent}` renders the same comment UI for any event kind, not just longform articles. Two modes:

| Parent type | Example kinds | Root tags | Parent tags | `current` / comment key |
|-------------|---------------|-----------|-------------|-------------------------|
| Addressable (30000–39999 with `d` tag) | 30023 articles, 30040 publications, 39089 follow packs, 1450 tabular data (when addressable), 10015 interests | `A`, `K`, `P` | `a`, `k`, `p` | `kind:pubkey:d-tag` coordinate |
| Non-addressable | 1 notes, 20 pictures, 21/22 videos, 34235/34236 legacy video, generic unknown | `E`, `K`, `P` | `e`, `k`, `p` | 64-hex event id |

Gating: the UI is suppressed for kinds that already have dedicated flows and normally redirect before the event template is reached (30023/30024 articles, 30004–30006 curation sets, 42 chat).

Server-side branching:
- 
- `SocialEventService::getComments($ref, $since, $authorPubkey)` detects coordinate vs event id (contains `:` → coordinate; 64-hex → event id) and now queries both tag-case variants (`#A` + `#a`, or `#E` + `#e`) so comments from clients with different NIP-22 casing conventions are still fetched.
- `FetchCommentsMessage($coordinate, $authorPubkey = null)` carries the pubkey hint through to the handler.
- `FetchCommentsHandler` performs one-hop thread hydration after the root fetch: it takes recent kind:1111 ids from DB + fresh relay hits and fetches comments that reference those ids (`e`/`E`) to quickly fill reply chains.
- `CommentController::publish` accepts either an `A` tag (addressable root) or an `E` + `P` tag pair (non-addressable root) to resolve commenter + parent-author relays for publishing.

The database layer (`EventRepository::findCommentsByCoordinate`) now anchors by explicit root tags (`A/a` or `E/e`), whitelists direct comment/zap/reaction kinds, and uses a recursive query to include nested kind:1111 replies plus related zaps (`9735`) that point at comments in that thread.

## Article reactions

Article-level NIP-25 reactions (`kind 7`) are fetched with the comments payload only when they directly reference the article/event root. The `Comments` Live Component removes those reaction events from the comment-card list and renders them in a compact aggregate strip, so reactions never pass through the Markdown content renderer.

Reaction normalization follows NIP-25 and NIP-30:

- `+` and empty content are counted as likes and rendered as a heart with the distinct-pubkey count.
- `-` is treated as a dislike and is not rendered.
- `:shortcode:` is rendered as a custom emoji image only when a matching `["emoji", shortcode, url]` tag is present.
- Any other content is rendered as escaped literal text with a distinct-pubkey count.

Only distinct reacting pubkeys count within each bucket. Other article-tagged event kinds, such as highlights, are excluded from the comments query so they do not appear as empty comment cards.

## Lessons Learned

- **Comment fetching refactoring**: Page rendering reads local comments only; relay fetching is separate from the page-load path.
- **Database persistence**: Comments must be persisted to survive relay unavailability. The `Event` entity stores raw comment events alongside articles.
