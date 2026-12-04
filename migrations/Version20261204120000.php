<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index recent comment events for the bounded home discussion query';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // A failed concurrent build can leave an invalid index with this name.
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_event_recent_comments');
        $this->addSql('CREATE INDEX CONCURRENTLY idx_event_recent_comments ON event (created_at DESC, id) WHERE kind = 1111');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_event_recent_comments');
    }
}
