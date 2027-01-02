<?php

declare(strict_types=1);

// Run explicitly in the development PHP container. Concurrent builds require
// a real PostgreSQL table outside a transaction, so use a private schema.
use App\Doctrine\DBAL\NewsroomSchemaManagerFactory;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use DoctrineMigrations\Version20270102120000;
use Psr\Log\NullLogger;

require dirname(__DIR__, 2).'/vendor/autoload.php';
require dirname(__DIR__, 2).'/migrations/Version20270102120000.php';

$params = (new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql']))->parse(getenv('DATABASE_URL'));
$db = DriverManager::getConnection($params);
$name = 'test_event_indexes_'.bin2hex(random_bytes(8));
$db->executeStatement("CREATE SCHEMA $name");
try {
    $db->executeStatement("SET search_path TO $name");
    $db->executeStatement('CREATE TABLE event (id text PRIMARY KEY, pubkey text, kind int, created_at bigint, d_tag text, tags jsonb)');
    $db->executeStatement('CREATE INDEX idx_event_lower_id ON event (lower(id))');
    $db->executeStatement('CREATE INDEX unrelated ON event (kind)');
    $indexes = static fn () => $db->fetchAllKeyValue(<<<'SQL'
        SELECT indexrelid::regclass::text AS index_name, indexrelid FROM pg_index
        WHERE indrelid = 'event'::regclass AND indisvalid AND indisready ORDER BY indexrelid
        SQL);
    $repair = static function () use ($db): void {
        $migration = new Version20270102120000($db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement());
        }
    };
    $repair();
    $first = $indexes();
    $repair();
    if (count($first) !== 9 || $first !== $indexes()) {
        throw new RuntimeException('Expected six restored or new indexes and stable OIDs on rerun.');
    }

    $manager = (new NewsroomSchemaManagerFactory())->createSchemaManager($db);
    $table = $manager->introspectTable('event');
    if (!$table->hasIndex('unrelated') || $table->getPrimaryKey() === null || count($table->getIndexes()) !== 2) {
        throw new RuntimeException('Unexpected indexes visible to Doctrine: '.implode(', ', array_keys($table->getIndexes())));
    }
    echo "Event index repair and schema protection passed.\n";
} finally {
    $db->executeStatement("DROP SCHEMA $name CASCADE");
}
