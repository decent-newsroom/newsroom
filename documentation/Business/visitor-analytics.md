# Visitor analytics

Open **Administration → Visitor analytics** at `/admin/analytics` to see the rolling seven days or last 24 hours. Both periods end at the displayed refresh time. The seven-day view also shows human page views and bot requests on the seven **completed UTC dates**. This table and the graph omit today and include the whole first day, so their sum can differ from the rolling total.

## Reading the numbers

- **Page views** count recorded non-bot page requests across the main site and hosted publications. The top ten pages group by both subdomain and path.
- **Unique visitors** count distinct non-empty cookie or session identifiers across the entire selected window. Revisiting a page on different days counts once for that page. Devices and cookie resets can create more than one identifier per person.
- **Referred views** include any non-empty referrer, including internal navigation.
- **Bot requests** include all recorded requests classified as bots from the user agent, including API traffic. The separate bot report compares raw bot and non-bot requests. Its non-bot count can include utility traffic.

The landing page links to reports without querying visits. The overview, daily graph, 24-hour and weekly subdomain totals, weekly unique subdomain visitors and top subdomain routes all read the same Redis snapshot. Missing data shows a pending or unavailable message. A snapshot older than 15 minutes carries a stale warning.

## Refreshing the overview

The cron service runs `admin:analytics:refresh` every five minutes and writes to `/var/log/cron-visit-analytics.log`. To populate the cache after deployment, run the following command or wait for cron.

```bash
docker compose exec php bin/console admin:analytics:refresh
```

`VisitSnapshotBuilder` uses the existing `(visited_at, id)` index from migration `Version20261203120000`. The first run reads one hour at a time back to midnight seven dates ago. There is no row cap on either overview window. Subsequent runs reuse completed hours and query only missing hours, the current hour, recent hours within a ten-minute grace period and the partial hours at rolling boundaries. Hour ranges are half-open to avoid double counting.

Hourly entries in `analytics.cache` expire after eight days. They contain page counts, referral and bot totals and binary SHA-256 digests of visitor identifiers for deduplication. No raw session IDs enter these entries. The refresh combines the hours from newest to oldest and publishes only the finished aggregate. PHP memory and Redis use grow with traffic and the number of different pages. A PostgreSQL advisory lock prevents overlapping refreshes. Each hour query has a five-second timeout. If the refresh fails, completed hours remain reusable and the previous overview stays available for up to seven days.

The new snapshot key starts empty on deployment. Late inserts, deletions and backfills to already cached hours require invalidating affected hours. Change the hour key version when changing historical page filters or the cached format.

## Other reports

Recent sessions, bot reports and subdomain reports wait for an explicit click. On-demand queries have a local 1.5-second PostgreSQL timeout. Fixed reports cache successful results for five minutes and failures for 30 seconds.

- **Recent sessions** opens from the overview. It shows up to 50 repeat sessions from the latest 5,000 recorded requests within the past week. On busy sites this sample can cover a shorter period.
- **Bot traffic** offers 24-hour, seven-day and 14-day comparisons, daily traffic and the most frequent bot user agents.
- **Subdomains** isolates hosted publication traffic. The 30-day breakdown and daily chart run separately on request.
- **Route lookup** at `/admin/analytics/route-lookup` accepts one exact stored path without a query string. It uses the route and timestamp index to count raw requests across all hosts, including bots and APIs, for today and the preceding six dates.

The sampled 30-day detail report was retired because its 100,000-request limit could cover only a small fraction of the advertised period and added a separate database query. The rolling overview provides page views and unique visitors. The removal leaves stored visits and the independent subdomain reports intact.

## Capture and exclusions

`VisitTrackingListener` records the path, time, visitor ID, referrer, hosted subdomain, user agent and bot classification. It skips subrequests, static files and prefetches. Non-API requests also skip non-GET methods, XMLHttpRequests and Turbo Frame loads. Capture happens before the response, so a recorded page request does not guarantee a successful render.

`VisitRoutePolicy` shares path exclusions between capture and generic page reports. These include admin and profiler paths, static asset directories, editor previews and recovery, keepalives, the Discover redirect, home stream updates, tab fragments, article sidebars, comments, related content, magazine frames, chapter parent lookups and media pagination. Historical rows can be filtered by path only. Visit records do not contain the original method or frame headers.

Raw API calls under `/api`, `/internal/api` and `/books/api` remain available for endpoint reporting. They and the synthetic `/zap/invoice-generated` record are excluded from generic page views. Publish counts and [MCP analytics](../MCP/mcp-server.md#admin-dashboard-analytics) remain separate.
