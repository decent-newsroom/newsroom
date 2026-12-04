# Visitor Analytics

## Visitor overview

Open `/admin/analytics` from the administration dashboard to see the last seven days or last 24 hours. Each window shows page views, unique visitor identifiers, bot requests, and page views with a referrer. The top ten pages are ranked by views and also show distinct visitor identifiers per page. The same path on two hosted subdomains appears as two pages.

A unique visitor is a distinct, non-empty browser-cookie or session identifier in the selected window. Cookie resets, separate devices, and session changes can give the same person several identifiers. Visitors on different pages are deduplicated in the overall total. Bot requests include recorded routes of any type and use the stored user-agent classification. Page metrics exclude bots, admin paths, public and internal APIs, asset routes, and editor previews.

## Refresh and performance

The administration landing page links to reports and loads without analytics queries. The visitor overview reads one precomputed Redis snapshot. `admin:analytics:refresh` builds both windows from the newest 200,000 recorded requests in the past seven days, using the `(visited_at, id)` index. PostgreSQL stops the indexed read after one additional row so the overview can flag only the windows affected by the cap. A flagged total describes the included requests and can undercount the full period.

The `cron` Docker service refreshes the snapshot every five minutes and logs to `/var/log/cron-visit-analytics.log`. The overview shows the generation time. A failed refresh leaves the previous snapshot available for up to seven days, with an out-of-date notice after 15 minutes. A missing snapshot has its own status. To populate it immediately after applying the concurrent index migration, run `docker compose exec php bin/console admin:analytics:refresh`.

The migration creates the index concurrently to allow normal visit writes during the build. Admin requests and their report frames are excluded from new visit capture, so opening the dashboard avoids an analytics insert and keeps admin activity out of new traffic data.

## Independent reports and route lookup

The existing detail, bot, and subdomain pages load independent reports. Fixed reports cache successful results for five minutes. Each PostgreSQL statement has a local 1.5-second limit, and failed reports show an unavailable state. Failed fixed reports are cached for 30 seconds to reduce immediate retry load. The daily visitor graph shows the last seven completed days.

Thirty-day detail metrics use at most the newest 100,000 recorded requests before applying time and human-traffic filters. Recent sessions use at most the newest 5,000 recorded requests and show up to 50 sessions. These reports can cover a shorter interval during busy periods.

The route lookup at `/admin/analytics/route-lookup` accepts one exact stored path such as `/topics` or `/search`. It shows recorded request counts for today and the six preceding calendar days, including bots, API requests, and visits on all subdomains. A `(route, visited_at)` index supports the lookup, which has the same statement limit and runs on demand. Visit records store paths without query strings.

## What is tracked

`VisitTrackingListener` stores the request path, timestamp, browser-cookie or session identifier, the HTTP referrer when present, and the hosted publication subdomain when applicable. It also records user-agent information and the resulting bot classification for operational reports.

### API utility analytics

API requests are still recorded in the `visit` table.

That allows endpoint-specific analytics, such as article publish activity from `/api/article/publish`, to continue working even though those requests are excluded from generic visitor totals.

### Subdomain analytics

When a visit lands on an Unfold subdomain (e.g. `support.decentnewsroom.com`), the `VisitTrackingListener` reads the `_unfold_subdomain` request attribute — already set by `UnfoldRequestListener` (priority 32, runs before the visit listener at priority 0) — and stores the subdomain name on the `Visit` entity.

The separate `/admin/analytics/subdomains` page includes:

- total subdomain visit counts (24h / 7d), each loaded independently
- unique subdomain visitors (last 7 days)
- visits broken down by subdomain (last 30 days)
- subdomain visits per day chart (last 30 days)
- top subdomain routes table (last 7 days)


Subdomain reports isolate visits with a non-null subdomain. Generic visitor totals include both main-domain and subdomain traffic.

## Excluded routes

### API routes

Generic visitor analytics exclude all requests under `/api/*`.

That exclusion is applied at query time:

1. **At capture time** — `/api/*` requests are still persisted as `Visit` records for targeted endpoint analytics.
2. **At query time** — generic visitor analytics ignore `/api/*` rows so they do not affect page-traffic metrics.

### Asset routes

All asset-serving routes are excluded at **capture time** — they are never persisted as `Visit` records. This covers:

- **Main-domain prefixes:** `/assets/`, `/icons/`, `/fonts/`, `/themes/`, `/favicon.ico`
- **Unfold bundle prefixes:** `/unfold-themes/`
- **Static file extensions:** `.ico`, `.png`, `.jpg`, `.jpeg`, `.gif`, `.svg`, `.webp`, `.avif`, `.css`, `.js`, `.map`, `.woff`, `.woff2`, `.ttf`, `.eot`, `.xml`, `.json`, `.webmanifest`
- **Service workers and manifests:** `/service-worker.js`, `/chat-sw.js`, `/manifest.webmanifest`

As a safety net, the same asset prefixes are also excluded at **query time** in `VisitRepository`, so any asset visits that were recorded before this change do not affect visitor metrics.

This keeps visitor counts focused on navigational page traffic instead of internal, utility, or static asset endpoints.

### Preview/partial routes

Editor preview routes serve HTML fragments (partials), not full pages. They are excluded at **capture time** — never persisted — and also at **query time** as a safety net for any previously recorded rows:

- `/editor/markdown/preview` — legacy Markdown preview panel exclusion kept for historical rows and compatibility
- `/article-editor/preview/` — article editor live preview

Article editor recovery requests to `/article-editor/recovery` and paths under `/article-editor/recovery/` are excluded at capture time. Page-view queries also filter out previously recorded recovery requests.

## Key files

| File | Role |
|---|---|
| `src/EventListener/VisitTrackingListener.php` | Captures public traffic |
| `src/Repository/VisitRepository.php` | Indexed overview and report queries |
| `src/Service/Admin/AdminDashboardService.php` | Snapshot refresh, cache reads, and bounded report loading |
| `src/Command/RefreshVisitAnalyticsCommand.php` | Scheduled and manual snapshot refresh |
| `src/Controller/Administration/VisitorAnalyticsController.php` | Visitor and MCP analytics pages |

See the [MCP analytics documentation](../MCP/mcp-server.md#admin-dashboard-analytics) for API usage reports.

## Notes

- API utility requests continue to be stored, and the repository retains publish/zap query methods. The lightweight overview does not execute those methods.
- Because `/api/*` rows are excluded from generic visitor analytics queries, API traffic is not included in visit totals, route tables, recent visits, or unique-visitor calculations.
