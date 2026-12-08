# Author Profiles & User Metadata

## Overview

User profiles are Nostr kind 0 events. The system maintains a `User` entity as a materialized projection of profile metadata, synced from Redis cache and relay fetches.

## Key Files

| Component | File |
|-----------|------|
| User entity | `src/Entity/User.php` |
| DTO | `src/Dto/UserMetadata.php` |
| Profile service | `src/Service/Nostr/UserProfileService.php` |
| Sync listener | `src/EventListener/UserMetadataSyncListener.php` |
| Sync service | `src/Service/UserMetadataSyncService.php` |
| Ingestion service | `src/Service/ProfileEventIngestionService.php` |
| Author controller | `src/Controller/AuthorController.php` |

## Profile Display

Author profile pages (`/p/{npub}`) show:
- Display name, NIP-05 badge, avatar, banner, about text
- Tabbed content: articles, highlights, media
- Articles read from the local database (never from the shared articles view, which may contain owner drafts)

Profile URLs require a lowercase `npub1` followed by 58 Bech32 characters.
The Bech32 decoder still validates the key and checksum. A trailing slash on the
profile URL is normalized by Symfony. Compatibility links of the form
`/p/{npub}/{nip05}` or `/p/{npub}/{nip05}/{tab}` redirect to the existing
profile or tab URL. The NIP-05 segment is an unverified hint: it is neither
used to select the profile nor fetched, and cannot override the npub. Normal
profile access and vanity redirects apply after the redirect. Direct visits to
non-stream tabs still redirect to the stream; Turbo Frame requests retain their
existing tab behavior.

## Author content refresh

Profile page loads are passive. The profile page, its Turbo tab frames, the stream, the follow-pack sidebar and media load-more read existing cached profile-tab views (even when stale) and existing local fallbacks only. They do not dispatch `RevalidateProfileCacheMessage`, profile metadata refreshes, or author-content fetches, and they never write or rebuild shared profile-tab views or the memoized media list. Cold profiles fall back to the existing database reads (media, highlights, owner drafts); the overview stays empty until a worker or explicit flow builds it. Owners and `?refresh` requests read the database directly but keep non-empty cached data if the local read is empty. Drafts remain owner-only. Author and member metadata come from Redis or the local database only; missing members render with default names.

Profile-tab views are rebuilt only by explicit flows: publishing in the editor, the admin RSS tools, `ProfileRegenerateCommand`, and the `async_profiles` worker. When such a revalidation runs, it may dispatch a background author-content fetch. The dispatcher throttles this to one fetch per author every five minutes and requests a six-hour freshness window. Visitors request public content types; the profile owner may also request owner-only types such as drafts.

The dispatched message leaves its relay list unset. The fetch handler then asks UserRelayListService for a bounded author-content relay set led by the author's declared write relays, rather than using the visiting viewer's follows-pool relays. It sends one combined relay query for the requested kinds, projects returned events, and invalidates profile-tab caches after saving new content. The regular local relay and other ingestion paths continue independently; no Active Indexing subscription is required.

Key implementation points: RevalidateProfileCacheHandler, FetchAuthorContentMessage, FetchAuthorContentHandler, and UserRelayListService. For missing content or contribution claims, follow the [ingestion audit guide](../../.agents/skills/audit-ingestion-path/SKILL.md) and measure unique persisted articles rather than fetch counts.

## Curation sets

The author curation-set page resolves the set and its members from locally stored
events and articles. Missing members remain visible as references; opening the
page does not itself fetch the set or dispatch a batch to hydrate its members.
A missing local item is not proof that it is absent from relays. Existing nested
profile components may still request profile refreshes independently.

## User Persistence

When a user logs in or their profile is fetched, a `User` entity is created/updated with:
- npub, hex pubkey, display name, NIP-05, picture, about, lud16
- Last-seen timestamp for activity tracking

## Lessons Learned

- **npub-to-hex conversion**: `UserMetadataSyncService` must convert npub to hex before calling `RedisCacheService::getMetadata()`. Missing this conversion caused silent sync failures.
- **UserMetadata DTO refactoring**: The `UserMetadata` DTO was introduced to provide typed access to profile fields instead of raw arrays/stdClass objects from Redis.
