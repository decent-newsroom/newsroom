# Essayist

Essayist is a membership relay and reading space for longform writing. Users request access and an administrator approves or rejects the request. The public relay gateway enforces membership through NIP-42.

## Membership

An approved user holds `ROLE_ESSAYIST_MEMBER` indefinitely, unless an administrator revokes it. Approval and revocation update the relay membership cache; revocation also disconnects active relay sessions. Existing member roles remain valid. The prior payment-based membership checks were retired by operator decision; historical payment and claim records are preserved, but no longer grant or expire access. Production usage of those checks has not been measured.

Zaps to members are optional and do not affect access. The member directory remains available to candidates, members and administrators.

For deployment, stop old cron instances before enabling the new membership flow:
the previous receipt and expiry jobs could otherwise still grant or revoke roles.
Deploy the updated application and crontab together, then restart cron and check
that neither retired command is scheduled.

## Application surfaces

| Surface | Purpose and access |
|---|---|
| `/essayist` | Public landing page and membership entry points. |
| `POST /essayist/request-access` | Authenticated, CSRF-protected candidate registration. |
| `/essayist/members` | Member directory with optional zaps for candidates, members, and admins. |
| `/essayist/feed` | Relay article feed for members and admins. |
| `/essayist/home` | Personalized relay article tabs and local member activity for members and admins. |
| `/essayist/read/{eventId}` | Member/admin view of an exact article revision from the Essayist relay. |
| `/admin/essayist` | Operator membership administration. |

The editor and article actions also support publishing/broadcasting to Essayist. [Exclusive articles](exclusive-articles.md) documents the local serving flag and its limits.

## Relay architecture

The public WebSocket path is Caddy → `essayist-gateway` → `strfry-essayist`. The Go gateway authenticates public clients and checks membership before proxying their WebSocket traffic. Its implementation is present; relay-level authentication is no longer a pending design item.

Application article feeds query the internal Essayist relay, because the local
article flag does not establish relay provenance. Internal relay access depends
on the Docker network boundary and application authorization. Local article
visibility controls are distinct from public relay authentication.

The development services use the `essayist` Compose profile; production overrides activate them. See [gateway configuration and troubleshooting](gateway.md).

## Key files

- [Controller](../../src/Controller/EssayistController.php)
- [Membership cache](../../src/Service/Essayist/EssayistMembershipCacheService.php)
- [Feed service](../../src/Service/Essayist/EssayistFeedService.php)
- [Home and activity](home.md)
- [Member relay pool](member-relay-pool.md)
