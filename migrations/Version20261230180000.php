<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index case-insensitive event identities for bounded workspace lookups';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // Remove invalid indexes left by an interrupted concurrent build.
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_event_lower_id');
        $this->addSql('CREATE INDEX CONCURRENTLY idx_event_lower_id ON event (lower(id))');
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_event_kind_lower_pubkey');
        $this->addSql('CREATE INDEX CONCURRENTLY idx_event_kind_lower_pubkey ON event (kind, lower(pubkey))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_event_lower_id');
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_event_kind_lower_pubkey');
    }
}
