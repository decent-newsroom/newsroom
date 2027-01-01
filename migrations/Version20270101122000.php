<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101122000 extends AbstractMigration
{
    public function getDescription(): string { return 'Add marketplace title and description to paid rooms'; }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE paid_room ADD title VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE paid_room ADD description TEXT DEFAULT NULL');
        $this->addSql("UPDATE paid_room SET title = SPLIT_PART(listing_coordinate, ':', 3), description = '' WHERE title IS NULL");
        $this->addSql('ALTER TABLE paid_room ALTER title SET NOT NULL');
        $this->addSql("ALTER TABLE paid_room ALTER description SET NOT NULL");
        $this->addSql("ALTER TABLE paid_room ALTER description SET DEFAULT ''");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE paid_room DROP description');
        $this->addSql('ALTER TABLE paid_room DROP title');
    }
}
