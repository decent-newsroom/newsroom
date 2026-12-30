<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Advance identity sequences left behind existing rows by migration 20260914160827';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
DO $$
DECLARE
    table_name text;
    sequence_name text;
    max_id bigint;
    sequence_value bigint;
    sequence_increment bigint;
BEGIN
    FOREACH table_name IN ARRAY ARRAY['article_in_publication', 'identity_user_link', 'monitored_relay'] LOOP
        -- Block ordinary inserts until the transactional sequence restart commits.
        EXECUTE format('LOCK TABLE %I IN SHARE ROW EXCLUSIVE MODE', table_name);
        sequence_name := pg_get_serial_sequence(table_name, 'id');
        IF sequence_name IS NULL THEN
            RAISE EXCEPTION 'No owned sequence found for %.id', table_name;
        END IF;

        SELECT seqincrement INTO sequence_increment FROM pg_sequence WHERE seqrelid = sequence_name::regclass;
        IF sequence_increment <> 1 THEN
            RAISE EXCEPTION 'Unexpected increment for sequence %: %', sequence_name, sequence_increment;
        END IF;

        EXECUTE format('SELECT max(id) FROM %I', table_name) INTO max_id;
        -- Read last_value directly: pg_sequence_last_value() returns NULL for
        -- an uncalled sequence, including one restarted well ahead of the rows.
        EXECUTE format('SELECT last_value FROM %s', sequence_name::regclass) INTO sequence_value;
        IF max_id IS NOT NULL AND sequence_value <= max_id THEN
            EXECUTE format('ALTER SEQUENCE %s RESTART WITH %s', sequence_name::regclass, max_id + 1);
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
