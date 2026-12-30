<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Advance both legacy and identity sequences attached to the affected tables';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
DO $$
DECLARE
    table_name text;
    table_oid regclass;
    seq record;
    max_id bigint;
    sequence_value bigint;
    sequence_count integer;
BEGIN
    FOREACH table_name IN ARRAY ARRAY['article_in_publication', 'identity_user_link', 'monitored_relay'] LOOP
        table_oid := to_regclass(table_name);
        IF table_oid IS NULL THEN
            RAISE EXCEPTION 'Missing table %', table_name;
        END IF;
        EXECUTE format('LOCK TABLE %s IN SHARE ROW EXCLUSIVE MODE', table_oid);
        EXECUTE format('SELECT max(id) FROM %s', table_oid) INTO max_id;
        sequence_count := 0;

        FOR seq IN
            SELECT s.oid::regclass AS name, p.seqincrement AS increment_by
            FROM pg_class s
            JOIN pg_sequence p ON p.seqrelid = s.oid
            JOIN pg_depend d ON d.classid = 'pg_class'::regclass AND d.objid = s.oid
            JOIN pg_attribute a ON a.attrelid = d.refobjid AND a.attnum = d.refobjsubid
            WHERE s.relkind = 'S' AND d.refclassid = 'pg_class'::regclass
              AND d.refobjid = table_oid AND a.attname = 'id' AND d.deptype IN ('a', 'i')
            ORDER BY s.oid
        LOOP
            sequence_count := sequence_count + 1;
            IF seq.increment_by <> 1 THEN
                RAISE EXCEPTION 'Unexpected increment for sequence %: %', seq.name, seq.increment_by;
            END IF;
            EXECUTE format('SELECT last_value FROM %s', seq.name) INTO sequence_value;
            IF max_id IS NOT NULL AND sequence_value <= max_id THEN
                EXECUTE format('ALTER SEQUENCE %s RESTART WITH %s', seq.name, max_id + 1);
            END IF;
        END LOOP;

        IF sequence_count = 0 THEN
            RAISE EXCEPTION 'No attached sequence found for %.id', table_name;
        END IF;
    END LOOP;
END $$
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Rewinding sequences could reuse existing IDs.');
    }
}
