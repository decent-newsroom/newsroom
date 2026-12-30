# NIP-11 relay information

Newsroom fetches NIP-11 relay information documents over HTTP. The document may contain the relay's name, software, supported NIPs, connection limitations and authentication requirements. Results are stored in PostgreSQL and cached in Redis for gateway preflight and administration. Operators can inspect and refresh them at `/admin/relay/nip11`; the refresh command and scheduled refresh remain available.

## Retired NIP-66 monitoring

NIP-66 monitoring and its admin directory have been retired because the operator no longer wants to maintain them. No production usage or unique contribution was measured for this decision. The retirement removes monitor fetching, trust management, observations and their influence on health latency. Migration `Version20261230160000` permanently drops the three monitor-specific tables and their records. Generic events already stored in the event table are retained, as are existing Redis health records; their latency averages may temporarily include earlier monitor observations until replaced by connection measurements or reset by an operator.

Pending monitor-fetch messages are acknowledged without fetching through a compatibility handler. Relay health tracking, muting, NIP-11 information, gateway status and filter statistics continue independently. The [NIP-66 reference](../NIP/66.md) describes the protocol, not an active monitoring feature.
