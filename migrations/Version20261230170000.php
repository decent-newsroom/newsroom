<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove the retired RSS manager role while preserving other user roles';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE app_user SET roles = (roles::jsonb - 'ROLE_RSS')::json WHERE jsonb_exists(roles::jsonb, 'ROLE_RSS')");
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Previous RSS manager role assignments cannot be recovered.');
    }
}
