# Media Discovery

## Overview

Database-backed media discovery system for NIP-68 (images, kind 20) and NIP-71 (video, kinds 21/22) events. Events are fetched from relays, persisted to the database, and displayed in a masonry layout.

## Architecture

1. **`CacheMediaDiscoveryCommand`** — dispatches async fetch and rebuilds cache from database (cron: every 6 hours)
2. **`FetchMediaEventsHandler`** — fetches from Nostr relays and persists to `Event` entity
3. **`EventRepository`** — queries media events with filtering (NSFW, muted users, hashtags)
4. **`MediaDiscoveryController`** — displays cached events with database fallback
5. **`Event` entity** — helper methods for media URL extraction, NSFW detection

## Media Manager

Route: `/media-manager` — allows users to browse and manage their uploaded media. Integrates with Blossom and NIP-96 media providers.

Published-post browsing is temporarily unavailable: the manager displays an
unavailable state without starting a request, and `GET /api/media/posts` returns
HTTP 503 with code `local_unavailable` and `Cache-Control: no-store`. The shared
event table does not record enough relay provenance or access context to safely
distinguish public events from restricted events. A local listing must not be
restored until that visibility can be established. Provider asset listing,
uploads and explicit publishing remain unchanged.

## Picture galleries in streams and event views

Kind-20 posts in home and author streams share the single-event polaroid gallery,
implemented by `Molecules:PictureGallery`. Signed `imeta` tags determine the
images and their order; caption URLs do not add images to the gallery. The main
image opens the event from a stream, while separate thumbnail buttons select
images without navigating away. Arrow keys, Home, and End also change selection.

The shared parser preserves repeated images, per-image alt text, fallback URLs,
dimensions, blurhash metadata, and valid user annotations. Explicit non-image
MIME types and non-HTTP(S) URLs are excluded. Content warnings and sensitive
labels keep gallery markup inert until the reader explicitly reveals it.
Failed images try their signed fallback URLs before showing an unavailable
message.

Picture captions and video descriptions use `Atoms:Content` with
`renderMedia=false`. Image URLs remain links, including extensionless trusted
image URLs and Markdown image syntax, rather than duplicating gallery images
inside the text. This mode renders link-only Markdown, escapes raw HTML, and
disables automatic external media embeds. Ordinary article rendering is
unchanged.

The single-event adapter remains `templates/partial/_gallery.html.twig`;
stream rows use the same component directly. Gallery interaction lives in
`assets/controllers/ui/gallery_controller.js`, with shared styling in
`assets/styles/03-components/picture-event.css`.

## Social interactions on media posts

Opening a photo or video post from a gallery brings up the same interactions
bar used on articles and highlights. Readers can open the comment composer,
like, repost, bookmark, share the permalink, or tip the author when payment
details are available. The bar appears once on the post, including posts with
multiple images. Gallery tiles can load without fetching interaction counts.
The comment composer stays hidden until the reader selects the comment action.

The bar supports picture events (kind 20), videos and short videos (kinds 21
and 22), and addressable videos (kinds 34235 and 34236). Likes and reposts
reference the displayed event ID. For addressable videos they also carry the
video coordinate. The discussion loads separately from the media.

### Key Files

| Component | File |
|-----------|------|
| Discovery controller | `src/Controller/Media/MediaDiscoveryController.php` |
| Manager API | `src/Controller/Api/MediaManagerApiController.php` |
| Media publisher | `src/Service/Media/MediaPublisher.php` |
| Provider registry | `src/Service/Media/MediaProviderRegistry.php` |
| Blossom provider | `src/Service/Media/BlossomMediaProvider.php` |
| NIP-96 provider | `src/Service/Media/Nip96MediaProvider.php` |
| Relay query | `src/Service/Media/MediaRelayQueryService.php` |

## Hydration Worker

Media events are ingested via the `subscribe-local-media` worker (kinds 20, 21, 22). The strfry router is configured to accept these event kinds.

## Performance

- Cache holds a precomputed subset for fast page loads
- NSFW filtering via `Event::isNsfw()` (checks content-warning tags)
- Muted pubkeys filtered via `MutedPubkeysService`
- Database index on `kind` column for efficient queries


## Tabbed Media Discovery

### Architecture

The media discovery page (`/multimedia`) mirrors the home feed tabbed pattern:

- **Route**: `GET /multimedia` renders the tab shell with Turbo Frame lazy loading
- **Route**: `GET /multimedia/tab/{tab}` returns `<turbo-frame id="media-tab-content">` partials
- **Controller**: `MediaDiscoveryController` dispatches to per-tab methods
- **Stimulus**: `media--media-discovery-tabs` handles client-side tab switching with abort/timeout/rollback

### Tabs

| Tab | Auth Required | Data Source | Fallback |
|-----|--------------|-------------|----------|
| Latest | No | Cache → DB (`findNonNSFWMediaEvents`) | Empty state |
| Follows | Yes | Local kind 10020 → local kind 3 → `findNonNSFWMediaEventsByPubkeys` | Regular local follows |
| Interests | Yes | Local kind 10015 → `findMediaEventsByHashtags` | Local-unavailable state |
| Collections | No | DB (`findLatestCurationCollections`) for kinds 30005/30006 | Empty state |

### Files

- `src/Controller/Media/MediaDiscoveryController.php` — tabbed controller
- `templates/pages/media-discovery.html.twig` — tab shell
- `templates/media/tabs/_latest.html.twig` — latest tab partial
- `templates/media/tabs/_follows.html.twig` — follows tab partial
- `templates/media/tabs/_interests.html.twig` — interests tab partial
- `templates/media/tabs/_collections.html.twig` — collections tab partial
- `assets/controllers/media/media-discovery-tabs_controller.js` — Stimulus controller

## Collections Tab

The Collections tab exposes locally persisted NIP-51 media boards from the database, mixing:

- **Kind 30005** — video playlists / curation sets
- **Kind 30006** — picture galleries / curation sets

### Data source rules

- Reads only from the local `event` table (no live relay query on tab load)
- Deduplicates to the newest version per `(pubkey, kind, d-tag)`
- Skips malformed or empty curation events that do not reference any `a` or `e` tags
- Excludes muted pubkeys through `MutedPubkeysService`
- Links each card to the existing curation route handled by `AuthorController::curationSet()`

## Media Follows (kind 10020)

### NIP-68 Compliance

Kind 10020 is a replaceable event (one per user, latest wins) containing `"p"` tags for followed media creators. Structure:

```json
{
  "kind": 10020,
  "tags": [
    ["p", "<hex-pubkey>", "<optional-relay-hint>", "<optional-petname>"],
    ["p", "<hex-pubkey>"]
  ]
}
```

### Implementation

- **Enum**: `KindsEnum::MEDIA_FOLLOWS = 10020`
- **Sync**: Added to `SyncUserEventsHandler::SYNC_KINDS` so it's fetched on login
- **Service**: `UserProfileService::getMediaFollows()` — DB-first with relay fallback, same pattern as `getFollows()`
- **Facade**: `NostrClient::getUserMediaFollows()` — pass-through
- **Follows tab**: Reads locally persisted kind 10020. If that list is absent or empty, it uses the local kind 3 follow list and shows the fallback banner. If neither is locally available, it reports a local miss rather than contacting relays.
- **Interests tab**: Reads the local kind 10015 list; a missing list is distinguished from an empty one.
- Other callers of `UserProfileService::getMediaFollows()` may still use its relay fallback.

### Files

- `src/Enum/KindsEnum.php` — added `MEDIA_FOLLOWS` case
- `src/MessageHandler/SyncUserEventsHandler.php` — syncs kind 10020 on login
- `src/Service/Nostr/UserProfileService.php` — `getMediaFollows()` method
- `src/Service/Nostr/NostrClient.php` — `getUserMediaFollows()` facade
- `src/Repository/EventRepository.php` — `findMediaEventsByPubkeys()`, `findNonNSFWMediaEventsByPubkeys()`

## Curation Collection Views

### Async sync for missing referenced media

When a kind `30005`/`30006` curation event references media via `e` tags that are not yet present in the local database, the page now renders immediately with placeholders and starts a background sync:

1. `AuthorController::curationSet()` detects missing referenced event IDs.
2. It dispatches `FetchMissingCurationMediaMessage` through Symfony Messenger.
3. `FetchMissingCurationMediaHandler` batch-fetches the missing IDs from relays via `NostrClient::getEventsByIds()`.
4. New events are persisted locally and published to Mercure on `/curation/{curationId}/media-sync`.
5. The page subscribes with `content--curation-mercure` and refreshes itself when the sync completes.

This keeps the initial response fast while still populating boards as the missing media arrives.

### Picture Collections (kind 30006) — Instagram-style

The picture curation set view displays images in a uniform square grid (3 columns, 4 on wide screens, 2 on mobile). Clicking an image opens a full-screen lightbox with keyboard navigation (←/→/Esc).

**Files:**
- `templates/pages/curation-pictures.html.twig` — grid template with lightbox
- `assets/styles/04-pages/curation-picture-grid.css` — grid + lightbox styles
- `assets/controllers/media/picture-gallery_controller.js` — lightbox Stimulus controller

### Video Collections (kind 30005) — YouTube Playlist-style

The video curation set view uses a two-column layout: a main video player on the left with a scrollable playlist sidebar on the right. Clicking a playlist item loads that video in the player.

**Files:**
- `templates/pages/curation-videos.html.twig` — playlist template
- `assets/styles/04-pages/curation-video-playlist.css` — playlist layout styles
- `assets/controllers/media/video-playlist_controller.js` — playlist Stimulus controller

## Translation Keys

All new user-facing text is under the `media:` namespace in `translations/messages.en.yaml`:

- `media.tab.latest`, `media.tab.follows`, `media.tab.interests`, `media.tab.collections`
- `media.follows.*` — sign-in required, no follows, fallback banner
- `media.interests.*` — sign-in required, no interests, configure link
- `media.collections.*` — heading, videos, pictures, empty state, item count label
