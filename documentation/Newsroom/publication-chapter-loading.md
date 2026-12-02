# Publication chapter loading

Publication indexes (`kind 30040`) reference chapter events (`kind 30041`) with `a` tags. Chapter rendering is DB-first: magazine pages resolve those coordinates from the local `event` table and render fetched chapters immediately.

The standalone chapter reader displays a local-missing state rather than
automatically fetching a missing chapter. The legacy `/api/fetch-chapter`
endpoint does not queue unknown targets: it lacks an authorized source and a
worker-side scope check. A safe explicit fetch action is still needed. Some
magazine routes outside the standalone reader still queue missing chapters on
page load, and rich embedded content may independently trigger relay work.

Existing publications can be healed with:

```bash
docker compose exec php bin/console magazines:backfill-chapters
```

Use `--dry-run` to preview missing chapter fetches before queueing them.
