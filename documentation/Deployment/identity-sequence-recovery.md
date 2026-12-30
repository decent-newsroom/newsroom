# Identity sequence recovery

Migration `Version20260914160827` replaced the ID generators on three existing tables without advancing the new sequences to cover existing rows: `article_in_publication`, `identity_user_link`, and `monitored_relay`. A collision on `identity_user_link_pkey` can cause a 500 when a login needs a new identity link. The same issue can affect inserts into the other two tables.

`Version20261230140000` locks those tables and advances each lagging owned sequence past the highest stored ID. It leaves sequences already ahead of their tables alone and does not change rows. The migration is irreversible: rewinding a sequence could reuse IDs.

## Production procedure

1. Take a verified database backup. Schedule a short maintenance window and stop all application, worker, cron, and external writers that can insert into the three tables. This also covers clients that reserve sequence IDs before inserting. Keep PostgreSQL available.
2. Deploy the image containing the repair migration using the normal production configuration. The PHP container's entrypoint automatically runs pending migrations on startup. Review `doctrine:migrations:status` and any other pending migrations before deploying; startup can execute all pending migrations, not only this repair. Ensure the database role used by migrations owns the sequences and may lock the tables and alter their sequences.
3. Check migration output and confirm `DoctrineMigrations\Version20261230140000` is recorded as executed. If the deployment does not run migrations automatically, run the usual migration command from the production PHP container:

   ```sh
   docker compose --env-file .env.prod.local -f compose.yaml -f compose.prod.yaml exec php bin/console doctrine:migrations:migrate --no-interaction
   ```

4. Before restarting writers, run the following read-only query using a PostgreSQL role with sequence visibility. It shows the maximum stored ID and the last reserved sequence value. A sequence just restarted by this migration reports `NULL` until its next use; insufficient sequence privileges can also yield `NULL`. A non-null sequence value for a nonempty table should be at least its maximum ID.

   ```sql
   SELECT 'identity_user_link' AS table_name, max(id) AS max_id,
          pg_sequence_last_value(pg_get_serial_sequence('identity_user_link', 'id')::regclass) AS sequence_value
   FROM identity_user_link
   UNION ALL
   SELECT 'article_in_publication', max(id),
          pg_sequence_last_value(pg_get_serial_sequence('article_in_publication', 'id')::regclass)
   FROM article_in_publication
   UNION ALL
   SELECT 'monitored_relay', max(id),
          pg_sequence_last_value(pg_get_serial_sequence('monitored_relay', 'id')::regclass)
   FROM monitored_relay;
   ```

   A `NULL` value alone does not confirm the next ID; check migration status and permissions. If a non-null value is below the maximum, investigate before resuming writes. Do not manually lower a sequence or delete identity links to resolve the error.
5. Resume writers and test login with an identity that does not yet have a link, plus one that does. Check application logs for further unique-constraint errors and verify inserts into the other affected tables through their normal workflows.

The audit above covers the three existing tables whose IDs were changed to identity columns in that migration's `up()` method. Its other changes, including dropped tables and indexes, are separate from this sequence repair.
