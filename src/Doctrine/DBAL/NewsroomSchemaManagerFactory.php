<?php

declare(strict_types=1);

namespace App\Doctrine\DBAL;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\PostgreSQLSchemaManager;
use Doctrine\DBAL\Schema\SchemaManagerFactory;

final class NewsroomSchemaManagerFactory implements SchemaManagerFactory
{
    public function createSchemaManager(Connection $connection): AbstractSchemaManager
    {
        $platform = $connection->getDatabasePlatform();
        if (!$platform instanceof PostgreSQLPlatform) {
            return $platform->createSchemaManager($connection);
        }

        return new class($connection, $platform) extends PostgreSQLSchemaManager {
            // ORM metadata cannot express the expressions, sort directions and GIN
            // operator class. Leave these exact indexes under migration control.
            protected function _getPortableTableIndexesList(array $rows, string $tableName): array
            {
                $indexes = parent::_getPortableTableIndexesList($rows, $tableName);
                if ($tableName === 'event' || $tableName === 'public.event') {
                    unset(
                        $indexes['idx_event_pubkey_kind_created'],
                        $indexes['idx_event_kind_lower_pubkey'],
                        $indexes['idx_event_lower_id'],
                        $indexes['idx_event_recent_publications'],
                        $indexes['idx_event_recent_comments'],
                        $indexes['idx_event_tags_containment_gin'],
                        $indexes['idx_event_publication_slug'],
                    );
                }

                return $indexes;
            }
        };
    }
}
