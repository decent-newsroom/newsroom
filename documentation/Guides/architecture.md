# Architecture

Decent Newsroom turns signed Nostr events into local records that Symfony can query and render. This guide maps those records to the code that reads them. For a walk through a single request, read [The architecture of Decent Newsroom](../Magazine/Foundations/architecture.md).

## Runtime

| Component | Responsibility | Source of configuration |
|---|---|---|
| Symfony and FrankenPHP | PHP application, Caddy web server, Mercure hub | [composer.json](../../composer.json), [frankenphp](../../frankenphp/) |
| PostgreSQL | Articles, events, profiles, publication graph and database-backed search | [Compose](../../compose.yaml), [Doctrine configuration](../../config/packages/doctrine.yaml) |
| Redis | Cache, sessions, view store, Messenger streams | [package configuration](../../config/packages/), [development Compose override](../../compose.override.yaml) |
| strfry | Local relay and router | [relay configuration](../../docker/strfry/) |
| Elasticsearch | Optional for article search. The Books service uses its own configured index. | [Article search](../Elasticsearch/elasticsearch.md), [Books API](../API/books-api.md) |

PHP and Symfony requirements live in `composer.json`. Keep the PostgreSQL image version and Doctrine's `serverVersion` consistent. Check the effective Compose configuration when diagnosing differences between environments.

The development Compose override supplies local Redis and source mounts. Production configuration is separate. See [setup](../../docs/SETUP.md) and [production deployment](../../docs/production.md).

## Application and package boundaries

The application owns HTTP flows, domain entities, projections, and integration adapters under `src/`. Reusable Nostr kernel, client, identity, signing, relay gateway, and bookshelf functionality is installed as Composer packages. Their bundle registration is in [config/bundles.php](../../config/bundles.php); their versions and sources are in [composer.lock](../../composer.lock).

Unfold is a Composer path dependency developed in [packages/unfold-bundle](../../packages/unfold-bundle/). Application-facing relay services under [src/Service/Nostr](../../src/Service/Nostr/) connect the packaged infrastructure to Newsroom's user context and persistence.

The [Books API](../API/books-api.md) runs as a separate Symfony service under [books-service](../../books-service/). Caddy routes `/books/api/*` to it. The web Bookshelf uses shared query code directly. Check the API and the web reader separately when investigating a missing title.

## Event and read flow

The [editor controller](../../src/Controller/Editor/EditorController.php) checks a signed submission, saves the article locally and attempts relay publication. A successful local commit leaves relay acceptance unverified. Subscription workers and asynchronous handlers also ingest events. A projection is a local representation built from an event for a particular query. The [graph layer](../../src/Service/Graph/) maintains identities and references for publication traversal.

### Following an article request

1. [ArticleController](../../src/Controller/Reader/ArticleController.php) handles `/p/{npub}/d/{slug}`. [ArticlePageLoader](../../src/Service/Reader/ArticlePageLoader.php) checks author visibility, looks up the latest local kind `30023` row for that author and slug, and applies access rules before rendering.
2. The HTML path reuses processed HTML on the article row or converts the stored Markdown locally. [RedisCacheService](../../src/Service/Cache/RedisCacheService.php) supplies author metadata from cache, the local user record or a default. This call disables refresh on a miss.
3. The [article template](../../templates/pages/article.html.twig) loads discussion in a separate lazy Turbo Frame. The [comments component](../../src/Twig/Components/Organisms/Comments.php) starts with events indexed by article coordinate.
4. A missing article returns a private, non-cacheable 404. For eligible public addresses, the reader can initiate a separate [browser relay search](../Reader/async-event-fetch.md). A restricted target must remain restricted. See the [page read tests](../../tests/Unit/Controller/ArticlePageReadTest.php).

### Different pages read different records

The [home feed](../../src/Controller/Reader/HomeFeedController.php) uses a [shared recent-article view with a local fallback](../../src/Service/LatestArticles/RecentArticlesFeed.php), then filters the result for the viewer. [Author profiles](../../src/Controller/AuthorController.php) read authored articles from PostgreSQL and use a worker-built overview for editorial relationships. An absent list of publications and a missing article body therefore call for different investigations.

See [Nostr publishing](nostr-cms.md), [Redis views](../Redis/redis-views.md), [deletion handling](../Nostr/nip-09-deletion.md), and [Unfold](../Unfold/unfold.md).

## Background work

| Service | Responsibility |
|---|---|
| `worker` | Messenger consumers for content and low-priority jobs |
| `worker-relay` | Persistent local relay subscriptions for articles, media, publications, and user context |
| `worker-profiles` | Profile refresh daemon and profile message consumer |
| `cron` | Scheduled maintenance, fetching, and cache refresh |
| `relay-gateway` | Optional persistent external relay connection pool (`gateway` profile) |
| `strfry-essayist`, `essayist-gateway` | Optional Essayist relay and public ingress (`essayist` profile) |
| `mcp` | Optional read-only MCP service backed by the internal article API (`mcp` profile) |

[Messenger configuration](../../config/packages/messenger.yaml) routes messages through `async`, `async_low_priority` and `async_profiles`. Check the [worker managers](../Processes/workers.md) for consumers and [crontab](../../docker/cron/crontab) for scheduled work. Recent articles refresh every 15 minutes and home publication cards every five minutes. These intervals describe scheduled attempts, with no guarantee of delivery by a particular time.

## Relay selection

Many [page reads](../Nostr/local-page-reads.md) use only local data. Where a network lookup is needed, signed-in operations can augment the configured relay set with NIP-65 lists and follows. Keep those choices scoped to the user. An explicit browser fetch for a public article can also use its author's advertised write relays.

The optional [relay gateway](../Nostr/relay-gateway-service.md) handles persistent connections and relay authentication. Publishing and fetching may use different relay paths.

## Frontend

Twig renders pages and reusable components in `templates/components/`. Symfony UX Live Components provide server-backed interactions. Stimulus controllers and Turbo handle browser behaviour.

AssetMapper serves JavaScript and CSS from `assets/`, with packages declared in `importmap.php`. TypeScript under `assets/typescript/` is compiled through the TypeScript bundle. Styles and scripts belong in assets rather than inline templates. Translated UI strings live in `translations/messages.*.yaml`.

See [development](development.md) for the working conventions and [the documentation index](../INDEX.md) for individual features.
