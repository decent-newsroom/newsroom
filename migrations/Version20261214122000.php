<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214122000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index exact Nostr event ID lookups across article projections';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // A failed concurrent build can leave an invalid index with the same name.
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_article_event_id');
        $this->addSql('CREATE INDEX CONCURRENTLY idx_article_event_id ON article (event_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_article_event_id');
    }
}
