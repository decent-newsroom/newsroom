# Relay Administration

## Overview

The relay admin interface at `/admin/relay` provides monitoring and management of the strfry relay and the relay pool.

## Features

- **Pool status**: Per-relay health scores, AUTH status, latency, last success/failure
- **Subscription worker heartbeats**: Monitor article, media, and magazine hydration workers
- **Gateway status**: Connection count, active subscriptions (when `RELAY_GATEWAY_ENABLED=true`)
- **Recent events**: Locally stored articles and highlights, ordered by event creation time, with kind, ID, timestamp and content preview. These are not a snapshot of strfry.
- **Manual sync trigger**: The existing POST endpoint reports that web sync is unavailable and points to the CLI.

The dashboard and its read endpoints never probe or query a relay. Container
and port status are unknown; Redis relay health exposes historical last
success/failure timestamps, not current reachability. Health data can expire
or be unavailable. `/stats` reports unavailable relay totals and accessibility
as `null` rather than estimated or fabricated values. `/events` preserves its
event-array schema, sets `X-Event-Source: local-database`, and reads only
locally persisted kinds 30023 and 9802. A database failure is an error, not an
empty successful result. Neither the dashboard nor its relay filter controller
polls these endpoints; clients that poll the JSON endpoints receive the same
local-only behavior. Explicit POST actions, including NIP-11 refresh, are unchanged.
The shared authenticated layout can still open Mercure event streams for
updates and relay AUTH challenges; these are not relay WebSocket connections
or dashboard status polls.

## Routes

| Route | Purpose |
|-------|---------|
| `/admin/relay` | Main dashboard |
| `/admin/relay/stats` | JSON stats endpoint |
| `/admin/relay/events` | JSON recent events |
| `/admin/relay/status` | JSON full status |

## Key Files

- `src/Controller/Administration/RelayAdminController.php`
- `src/Service/Admin/RelayAdminService.php`
- `templates/admin/relay/index.html.twig`
