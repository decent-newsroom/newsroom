<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101215900 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track successful signed publication of paid room listings';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE paid_room ADD COLUMN IF NOT EXISTS published_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_paid_room_published ON paid_room (published_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS idx_paid_room_published');
        $this->addSql('ALTER TABLE paid_room DROP published_at');
    }
}
