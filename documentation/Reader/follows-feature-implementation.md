# Following Feed

`/follows` displays up to 50 recent articles from the signed-in reader's Nostr
contacts. Logged-out readers see a sign-in notice; empty follow lists and missing
articles have dedicated empty states.

## Data flow

1. `FollowsController` decodes the user's npub and reads the latest kind `3` event
   through `EventRepository::findLatestByPubkeyAndKind()`.
2. It extracts followed pubkeys from `p` tags. A missing local event is shown
   separately from an empty follow list; this read does not fetch or queue a
   relay backfill. Login sync and the explicit Settings sync can hydrate it.
3. `ArticleRepository::findLatestByPubkeys()` retrieves complete articles,
   overfetches, and deduplicates revisions by coordinate before applying the limit.
4. `RedisCacheService::getMultipleMetadata(..., refreshOnMiss: false)` supplies
   locally cached or stored author metadata without scheduling refreshes.

The `idx_article_pubkey_created` index supports the author/date query; migration
`Version20260320180000` creates it.

## Integration

- `src/Controller/Newsroom/FollowsController.php`
- `templates/follows/index.html.twig`
- `src/Repository/ArticleRepository.php`

The [home feed](home-feed-logged-in.md) includes followed authors in its combined
Articles feed. Its old standalone Follows tab is not currently dispatched.
