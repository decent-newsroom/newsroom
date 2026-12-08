# Raw relay feeds: retirement

## Decision and scope

The operator decided to remove raw relay streams, including the public relay
feed pages and the Essayist sidebar's shared live stream. The former displayed
unprocessed kind 30023 cards, bypassing ingestion and QA; its WebSocket
subscriptions, Redis buffers, Mercure topics and dedicated workers carried
ongoing operational cost. Production usage, unique contribution, and measured
cost are unknown; this decision is not based on a claimed usage metric.

The public relay suggestion form, Essayist keepalive endpoint and live updates
have no replacement. `/relay-feed` and its descendants return an empty HTTP
410 tombstone for all methods, without invoking profile or relay work.
Essayist's dedicated article feed, personalized article tabs and latest
sidebar were subsequently restored using the internal Essayist relay as their
source. This does not restore the retired shared live stream or generic raw
relay feed. Local member activity, membership, relay ingestion, and other
relay infrastructure remain in service.

## Data fate

No database, membership, article, or role data is removed. The retired
`relay_feed:url:*`, `relay_feed:buffer:*`, and `relay_feed:seen:*` Redis keys
expire naturally after at most one hour from their last write; the
`relay_feed:active:*` keys expire after at most ten minutes. They are
ephemeral and are not migrated. The operator accepts loss of those raw
buffers. Existing open browser tabs lose updates after cutover and should be
reloaded.

## Deployment and queued messages

Coordinate the rollout rather than mixing old and new processes indefinitely:

1. Stop all old web producers and worker replicas, including manually started
   consumers. Ensure old subscription windows have stopped; otherwise an old
   process can continue publishing and re-enqueueing until it exits.
2. The old environment-prefixed Redis stream
   `<environment>:messenger:async_relay_feeds` is no longer consumed. Its
   pending and queued messages are deliberately abandoned, not replayed; it
   does not expire automatically. After confirming no old process uses it, an
   operator may delete only that dedicated stream if desired.
3. Older deployments routed `App\Message\StartRelayFeedMessage` to
   `async_low_priority`. The retained compatibility message and no-op handler
   decode these legacy jobs, log their disposal, and let shared consumers
   acknowledge them normally, with no relay connection or redispatch. Do not
   purge the shared stream: it contains unrelated jobs. Existing failed jobs
   remain in their configured failure transport unless an operator retries
   them; retrying compatible feed jobs also disposes of them.
4. Deploy the new web and worker processes. Confirm the two normal worker
   consumers and the separate relay/profile workers are running; check logs
   for discarded legacy jobs and any decoding failures.

Rolling back to old code restores the feature and may resume any surviving
queued messages; do not replay retired queues unintentionally.
