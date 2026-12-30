<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ensure event tags have a usable JSONB GIN containment index';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // An older migration can create a B-tree under the misleading name
        // idx_event_tags_gin. Check the actual access method and operator class.
        $exists = $this->connection->fetchOne(<<<'SQL'
            SELECT EXISTS (
                SELECT 1
                FROM pg_index i
                JOIN pg_class idx ON idx.oid = i.indexrelid
                JOIN pg_am am ON am.oid = idx.relam
                JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attname = 'tags'
                JOIN pg_opclass op ON op.oid = i.indclass[0]
                WHERE i.indrelid = 'event'::regclass
                  AND i.indisvalid AND i.indisready
                  AND i.indnkeyatts = 1 AND i.indkey[0] = a.attnum
                  AND i.indpred IS NULL AND i.indexprs IS NULL
                  AND am.amname = 'gin'
                  AND op.opcname IN ('jsonb_ops', 'jsonb_path_ops')
            )
            SQL);

        if ($exists === true || $exists === 1 || $exists === '1' || $exists === 't') {
            return;
        }

        // A failed concurrent build can leave an invalid index with this name.
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_event_tags_containment_gin');
        $this->addSql('CREATE INDEX CONCURRENTLY idx_event_tags_containment_gin ON event USING GIN (tags jsonb_path_ops)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_event_tags_containment_gin');
    }
}
