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
- Articles fetched from Redis view store with DB fallback

## Author content refresh

A profile-tab revalidation may dispatch a background author-content fetch. The dispatcher throttles this to one fetch per author every five minutes and requests a six-hour freshness window. Visitors request public content types; the profile owner may also request owner-only types such as drafts.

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
