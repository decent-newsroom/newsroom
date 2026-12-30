# Identity sequence recovery

Migration `Version20260914160827` changed ID generators on three existing tables without advancing the new sequences to cover existing rows: `article_in_publication`, `identity_user_link`, and `monitored_relay`. The old serial sequence can remain attached alongside the new identity sequence. `pg_get_serial_sequence` can return the old sequence, so checking it alone can miss the active identity sequence. A collision on `identity_user_link_pkey` can cause a 500 when a login needs a new identity link. The same issue can affect inserts into the other two tables.

`Version20261230140000` checked only one owned sequence per table and did not repair every affected identity sequence. `Version20261230150000` checks all sequences attached to each affected ID column and advances lagging sequences past the highest stored ID. It leaves sequences already ahead alone and does not change rows. The migration is irreversible: rewinding a sequence could reuse IDs. Two sequences cannot safely allocate IDs independently for the same table indefinitely; identify and remove or change any writer that still uses the legacy sequence, after verifying its use.

## Production procedure

This procedure describes the original sequence repair. After `Version20261230160000` retires NIP-66, `monitored_relay` no longer exists: omit that table and its sequences from the checks below. Pending migrations run in order, so the sequence repair precedes the retirement migration.

1. Take a verified database backup. Schedule a short maintenance window and stop all application, worker, cron, and external writers that can insert into the three tables. This also covers clients that reserve sequence IDs before inserting. Keep PostgreSQL available.
2. Deploy the image containing the repair migration using the normal production configuration. The PHP container's entrypoint automatically runs pending migrations on startup. Review `doctrine:migrations:status` and any other pending migrations before deploying; startup can execute all pending migrations, not only this repair. Ensure the database role used by migrations owns the sequences and may lock the tables and alter their sequences.
3. Check migration output and confirm `DoctrineMigrations\Version20261230150000` is recorded as executed. If the deployment does not run migrations automatically, run the usual migration command from the production PHP container:

   ```sh
   docker compose --env-file .env.prod.local -f compose.yaml -f compose.prod.yaml exec php bin/console doctrine:migrations:migrate --no-interaction
   ```

4. Before restarting writers, inspect all the sequences using a PostgreSQL role with sequence visibility. A sequence just restarted by this migration reports `NULL` until its next use; insufficient sequence privileges can also yield `NULL`. Compare non-null values with the maximum ID in the corresponding table.

   ```sql
   SELECT schemaname, sequencename, increment_by, last_value
   FROM pg_sequences
   WHERE sequencename LIKE 'identity_user_link%'
      OR sequencename LIKE 'article_in_publication%'
      OR sequencename LIKE 'monitored_relay%'
   ORDER BY schemaname, sequencename;

   SELECT 'identity_user_link' AS table_name, max(id) AS max_id FROM identity_user_link
   UNION ALL SELECT 'article_in_publication', max(id) FROM article_in_publication
   UNION ALL SELECT 'monitored_relay', max(id) FROM monitored_relay;
   ```

   A `NULL` value alone does not confirm the next ID; check migration status and permissions. If a non-null value is below the maximum, investigate before resuming writes. Do not manually lower a sequence or delete identity links to resolve the error.
5. Resume writers and test login with an identity that does not yet have a link, plus one that does. Check application logs for further unique-constraint errors and verify inserts into the other affected tables through their normal workflows.

The audit above covers the three existing tables whose IDs were changed to identity columns in that migration's `up()` method. Its other changes, including dropped tables and indexes, are separate from this sequence repair.
