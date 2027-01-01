<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101121000 extends AbstractMigration
{
    public function getDescription(): string { return 'Allow zero-price room listings'; }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE paid_room DROP CONSTRAINT chk_paid_room_price');
        $this->addSql('ALTER TABLE paid_room ADD CONSTRAINT chk_paid_room_price CHECK (price_sats >= 0 AND price_sats <= 2100000000000000)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE paid_room DROP CONSTRAINT chk_paid_room_price');
        $this->addSql('ALTER TABLE paid_room ADD CONSTRAINT chk_paid_room_price CHECK (price_sats > 0 AND price_sats <= 2100000000000000)');
    }
}
