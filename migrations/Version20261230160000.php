<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove retired NIP-66 monitor observations and trusted monitors';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS monitored_relay');
        $this->addSql('DROP TABLE IF EXISTS relay_monitor');
        $this->addSql('DROP TABLE IF EXISTS trusted_relay_monitor');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Retired monitor observations and trust records cannot be restored.');
    }
}
