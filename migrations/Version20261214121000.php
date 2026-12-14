<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214121000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index the home publication window in feed order, including ties on event ID';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // An interrupted concurrent build may have left an invalid index.
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_event_recent_publications');
        $this->addSql('CREATE INDEX CONCURRENTLY idx_event_recent_publications ON event (created_at DESC, id ASC) WHERE kind = 30040');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_event_recent_publications');
    }
}
