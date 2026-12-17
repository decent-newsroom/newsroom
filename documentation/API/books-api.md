# Books API

The Books API is a public, read-only Elasticsearch API for Nostr publication events. A separate Symfony service serves `/books/api/*` and reads the external Books alias. The web Bookshelf uses the shared query code directly.

The implementation contract is [src/Api/Books/swagger.json](../../src/Api/Books/swagger.json). It lists the six supported read-only endpoints.

## Configuration

Copy `.env.books.local.template` to `.env.books.local` and set `BOOKS_ELASTICSEARCH_HOST`, the connection settings, and `BOOKS_ELASTICSEARCH_INDEX` if it differs from `gutenberg-books`. Use credentials scoped to `read` and `view_index_metadata` on the Books alias for queries and readiness checks. Elasticsearch failures return `503`. [Elasticsearch index check privileges](https://www.elastic.co/docs/api/elasticsearch/operation/operation-indices-exists)

Each Elasticsearch request has a 15-second deadline and a two-second connection timeout. Query failure logs include the duration and any cURL error or Elasticsearch HTTP status, with request values omitted.

## Deploy and route traffic

### Route through Newsroom Caddy

1. Attach Books to the same Docker network as DN Caddy and strfry. The Caddy overlay uses `newsroom_default` unless `NEWSROOM_DOCKER_NETWORK` in `.env.books.local` names another existing network. Keep the overlay in subsequent Books deploys. Its image, resource limits, and rate-limit volume belong to its own Compose project.

2. Set `BOOKS_API_TRUSTED_PROXIES` in `.env.books.local` to the Caddy IP or a trusted Docker network CIDR, plus any trusted edge proxy addresses in the forwarded chain. If a separate edge proxy sits in front of Caddy, have it discard client-supplied forwarding headers and set `X-Forwarded-For` from verified addresses. Set `BOOKS_API_CADDY_TRUSTED_PROXIES` in `.env.prod.local` to a space-separated list of those edge proxy IPs or CIDRs as seen by Caddy. Caddy will forward the caller address to Symfony, where the per-client limits are applied. [Caddy proxy headers](https://caddyserver.com/docs/caddyfile/directives/reverse_proxy#headers) · [Symfony trusted proxies](https://symfony.com/doc/7.4/deployment/proxies.html)

3. For the [Books API breakdown on the MCP dashboard](../MCP/mcp-server.md#admin-dashboard-analytics), set `BOOKS_API_MCP_ANALYTICS_REDIS_HOST`, port and password in `.env.books.local` to the Redis instance used by Newsroom. A blank host disables collection. Set `BOOKS_API_MCP_ANALYTICS_TOKEN` to the MCP service's `INTERNAL_API_TOKEN` to distinguish authenticated MCP calls from other requests. With `.env`, `.env.prod.local`, and `.env.books.local` configured, deploy both projects from the production checkout.

   ```sh
   sh scripts/deploy-prod.sh
   ```

   The script builds all production images and checks `/readyz` from a disposable container on the Newsroom network. It starts or recreates Newsroom services only after this check succeeds, then waits for Compose to report the services running or healthy. It starts two `worker` replicas by default. Set `NEWSROOM_WORKER_REPLICAS` in the shell to use a different number, or pass `--no-cache` to rebuild without cached layers. On a fresh host it creates the network by preparing the database container before starting Books. If you deploy under a custom Compose project name, keep it in `.env.prod.local` and set `NEWSROOM_DOCKER_NETWORK` in `.env.books.local` to match.

   To deploy Books on its own, use the same Compose files and check readiness inside the Books container.

   ```sh
   docker compose --env-file .env.books.local -f compose.books.yaml -f compose.books.caddy.yaml up -d --build --wait
   docker compose --env-file .env.books.local -f compose.books.yaml -f compose.books.caddy.yaml exec books-api curl -fsS http://127.0.0.1:8080/readyz
   ```

4. Verify the existing public `/books/api/*` URL through Caddy. `/bookshelf` stays on the web application. MCP can use its existing `http://php` origin through Caddy, or you can set `NEWSROOM_BOOKS_API_BASE=http://books-api:8080` to call Books directly on the shared network. If you set an explicit origin, rebuild and recreate MCP and verify a book tool call.

   ```sh
   docker compose -f compose.yaml -f compose.prod.yaml --env-file .env.prod.local up -d --build --no-deps mcp
   ```

The Books process stays up during a restart of DN `php`. Public requests through DN Caddy are interrupted while that container restarts.

### Route directly from the edge proxy

Use `compose.books.yaml` on its own if the public Books URL must also stay reachable during a DN `php` restart. Route `/books/api` and `/books/api/*` on the existing public origin to `http://127.0.0.1:8081` for a proxy on the same host. A containerized proxy can join `newsroom-books_default` and use `http://books-api:8080`. Preserve the path, query string, method, and body. Configure trusted forwarding as above, with the direct edge peer in `BOOKS_API_TRUSTED_PROXIES`. For MCP, set `NEWSROOM_BOOKS_API_BASE` to the public origin or a directly reachable Books origin, then rebuild and recreate MCP before deploying the DN image that drops the Books HTTP routes.

### Verify the cutover

Keep the upstream and `/healthz` and `/readyz` private. `/healthz` checks the PHP runtime and `/readyz` also checks the Elasticsearch alias. Before cutover, verify a public lookup with a valid indexed ID, search, and CORS `OPTIONS`. Lower the limits in staging to check `429` and `Retry-After`. Verify that two client IPs have distinct budgets and a client-supplied `X-Forwarded-For` cannot reset a budget. With Books stopped, check a normal Newsroom page. For the direct edge route, also stop DN `php` and repeat the public API checks. To restore the original topology after cutover, restore a legacy DN image before reverting the proxy or MCP origin.

## Rate limits

Symfony applies a fixed one-minute window per client IP. `BOOKS_API_RATE_LIMIT` defaults to 120 for all Books operations combined. Section search and recommendations also share a tighter `BOOKS_API_EXPENSIVE_RATE_LIMIT` of 30. CORS preflights are exempt. A throttle response returns `429` with a `Retry-After` header in seconds, available to browser clients through CORS. Budget state is shared by the PHP workers through the mounted `rate_limits` volume. Use one Books container per deployment with this local counter store.

## Routes

All routes begin with `/books/api`.

| Method | Route | Response |
| --- | --- | --- |
| GET | `/events` | Bare array of events |
| POST | `/events/filter` | Bare array of events |
| GET | `/events/{eventId}` | Bare event object |
| POST | `/publications/search` | Bare array of kind 30040 events |
| POST | `/publications/recommendations` | Bare array of recommended kind 30040 events |
| POST | `/publications/sections/search` | Bare array of kind 30041 events |

Only those read endpoints are exposed. Publish, delete, and wiki routes are deliberately absent.

## Event filters

`GET /events` requires `since`, `until`, and `limit`. Repeat query keys for list fields, for example:

```text
/books/api/events?since=0&until=2000000000&limit=10&kinds=30040&%23T=The%20Republic
```

`POST /events/filter` requires `limit` and accepts `ids`, `authors`, `kinds`, `since`, `until`, and case-sensitive tag filters formed as `#` plus one ASCII letter. Limits are 1-100 and `since` cannot exceed `until`.

### Revision freshness

Coordinate lookups through `/events/filter` should supply `kinds: [30040]`,
the exact publisher in `authors`, and the identifier in `#d`. Results are sorted
by `created_at` descending, then Nostr `id` ascending, so `limit: 1` selects
the latest indexed revision for that coordinate, including NIP-01 timestamp
tie-breaking. A lookup with `ids`, or `/events/{eventId}`, remains an exact
revision lookup and must not be upgraded to a replacement.

Filters spanning multiple coordinates return a globally sorted event list,
not one current event per coordinate. Publication search ranks by relevance
before timestamp and is not a latest-coordinate lookup.

Freshness is limited to the configured Elasticsearch alias. This application
provides the read API, not the external Books index ingestion pipeline: a
replacement published to a relay but not ingested into that alias cannot be
returned by this API. The Bookshelf relay refresh is a separate client-side
resolution path and does not update the Books Elasticsearch index.

## Publication searches

`POST /publications/search` accepts optional `q`, `title`, `author`, `language`, `subject`, `d`, `identifier`, and `limit` (default 25, maximum 100). Structured metadata uses these canonical mappings:

- `title` -> `tags_flat.T`
- `author` -> `tags_flat.N`
- `language` -> `tags_flat.l`
- `subject` -> `tags_flat.t`
- `d` -> `tags_flat.d`
- URL `identifier` -> `tags_flat.s`; other identifiers -> `tags_flat.i`

`POST /publications/sections/search` requires `q` with at least four characters. Quoted queries are phrase searches; unquoted multi-word queries require all meaningful content words. Space and hyphen variants are searched together.

## Publication recommendations

`POST /publications/recommendations` finds publications with subjects or authors matching a seed publication:

```json
{
  "seed_event_id": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
  "exclude_ids": [],
  "limit": 10
}
```

Replace the example seed with an indexed kind `30040` event ID. `seed_event_id` is required and must contain exactly 64 hexadecimal characters. `exclude_ids` is optional, accepts full event IDs, and is limited to 100 supplied IDs before deduplication. IDs are normalized to lowercase and duplicate exclusions are accepted and deduplicated. `limit` defaults to 10 and must be an integer from 1 to 50. Unknown properties are rejected.

### Ranking and data flow

1. Look up the seed by its Nostr `id` field, independently of Elasticsearch's `_id`. A missing seed returns `404`; a seed of another kind returns `400`.
2. Read subjects from raw `t` tags and authors from raw `N` tags in `_source`. Ignore blank values and placeholder authors `anonymous` and `unknown` (case-insensitively). Deduplicate the remaining values while preserving spelling and case, retaining at most 50 subjects and 10 authors.
3. Build an Elasticsearch `more_like_this` query on `tags_flat.t` using an artificial document containing the seed subjects. Set `min_term_freq: 1`, `min_doc_freq: 1`, `max_query_terms: 25`, `minimum_should_match: 1`, and boost `3`. Add an exact author match on `tags_flat.N` with a constant boost of `1`.
4. Require at least one subject or author match and restrict candidates to kind `30040`. Exclude the seed and caller-provided IDs. Sort by `_score` descending, then `id` ascending. With no subjects, author matching alone is used; with neither signal, return `[]`.
5. Retrieve up to three times the requested limit, capped at 150 candidates. Skip malformed events, exclude the seed's `(kind, pubkey, d)` coordinate, and keep the highest-ranked result for each remaining coordinate when a `d` tag is present. Return at most `limit` events, without changing their signed fields.

The response is a bare `PubEvent` array. It may contain fewer results than requested, including an empty array, when metadata or distinct eligible candidates are insufficient. This bounded candidate pool is not backfilled with additional queries.

### Index requirements and limitations

Recommendations use the existing external alias and Elasticsearch connection. No new configuration, mapping changes, index writes, or reindexing are required for the Gutenberg mapping with `tags_flat.t` and `tags_flat.N` as `keyword` fields and `_source` available. Raw `tags` may have indexing disabled because seed metadata is read from `_source`.

Subject and author matching is exact and case-sensitive: `Science fiction` and `Science fiction -- History` are different keywords. Placeholder author labels do not count as an author signal; other inconsistent or overly broad source metadata can still reduce recommendation quality. This release does not use title or content similarity, chapter text, semantic embeddings, reader history, or personalization. Language filtering is not supported because the supplied Gutenberg mapping lacks `tags_flat.l`. Different editions are not merged by title; only repeated publication coordinates are deduplicated. Elasticsearch failures return `503`, with no database, relay, or discovery fallback.

### Key files

| File | Role |
| --- | --- |
| `src/Api/Books/Dto/PublicationRecommendationRequest.php` | Request validation and limits |
| `src/Api/Books/Elasticsearch/RecommendationQueryBuilder.php` | Native Elasticsearch similarity query and filters |
| `src/Api/Books/Service/PublicationRecommendationService.php` | Seed lookup, metadata extraction, and result deduplication |
| `src/Api/Books/Controller/PublicationController.php` | HTTP endpoint and existing API response handling |

Seed lookup is logged as `publications.recommendations.seed` and candidate retrieval as `publications.recommendations`; request values and event IDs are not logged.

### Verification

Run the focused Books API tests inside Docker:

```bash
docker compose exec php bin/phpunit tests/Unit/Api/Books
docker compose exec php bin/phpunit tests/Service/Api/Books/BooksApiKernelTest.php
```

The opt-in integration test at `tests/Service/Api/Books/PublicationRecommendationElasticsearchTest.php` verifies native MLT ranking against the Books keyword mapping, exact subjects, exclusions, coordinate deduplication, author-only recommendations, empty metadata, and Elasticsearch document IDs that differ from Nostr event IDs. Set `BOOKS_TEST_ELASTICSEARCH_URL` to a disposable Elasticsearch cluster reachable from the PHP container:

```bash
docker compose exec -e BOOKS_TEST_ELASTICSEARCH_URL=http://test-elasticsearch:9200 php bin/phpunit tests/Service/Api/Books/PublicationRecommendationElasticsearchTest.php
```

Replace the example URL with your test cluster. The test creates and deletes only a randomly named `books-recommendation-test-*` index; it does not use the production Books alias. Without this variable, the normal suite skips this integration test.

## Responses and errors

Successful responses follow the bare Mercury `PubEvent` schema with `content`, `created_at`, `id`, `kind`, `pubkey`, `sig`, and `tags`. Invalid requests return `400` with `{ "error": "Invalid request", "details": [...] }`. Missing IDs return `404`, exhausted budgets return `429`, and unavailable Elasticsearch or limiter storage returns `503`.
