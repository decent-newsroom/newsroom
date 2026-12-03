<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index visits by timestamp and ID for bounded analytics scans';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // A failed concurrent build can leave an invalid index with this name.
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_visit_visited_at_id');
        $this->addSql('CREATE INDEX CONCURRENTLY idx_visit_visited_at_id ON visit (visited_at, id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY idx_visit_visited_at_id');
    }
}
