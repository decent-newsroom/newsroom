<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Restore event lookup indexes and index publication slug lookups';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // A cancelled concurrent build leaves an invalid index that IF NOT EXISTS skips.
        $invalid = $this->connection->fetchFirstColumn(<<<'SQL'
            SELECT idx.relname FROM pg_index i
            JOIN pg_class idx ON idx.oid = i.indexrelid
            WHERE i.indrelid = 'event'::regclass AND NOT (i.indisvalid AND i.indisready)
            SQL);

        foreach ([
            'idx_event_pubkey_kind_created' => '(pubkey, kind, created_at DESC)',
            'idx_event_publication_slug' => '(d_tag, created_at DESC) WHERE kind = 30040',
            'idx_event_kind_lower_pubkey' => '(kind, lower(pubkey))',
            'idx_event_recent_publications' => '(created_at DESC, id ASC) WHERE kind = 30040',
            'idx_event_recent_comments' => '(created_at DESC, id) WHERE kind = 1111',
            'idx_event_tags_containment_gin' => 'USING GIN (tags jsonb_path_ops)',
        ] as $name => $definition) {
            if (in_array($name, $invalid, true)) {
                $this->addSql("DROP INDEX CONCURRENTLY IF EXISTS $name");
            }
            $this->addSql("CREATE INDEX CONCURRENTLY IF NOT EXISTS $name ON event $definition");
        }
        $this->addSql('ANALYZE event');
    }

    public function down(Schema $schema): void
    {
        // The other indexes belong to earlier migrations and may predate this repair.
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_event_publication_slug');
    }
}
