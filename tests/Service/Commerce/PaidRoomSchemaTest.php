<?php

declare(strict_types=1);

namespace App\Tests\Service\Commerce;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\Tools\SchemaTool;
use App\Entity\MerchantWallet;
use App\Entity\PaidRoom;
use App\Entity\RoomAdmission;
use DoctrineMigrations\Version20270101120000;
use DoctrineMigrations\Version20270101121000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../../../migrations/Version20270101120000.php';
require_once __DIR__ . '/../../../migrations/Version20270101121000.php';

final class PaidRoomSchemaTest extends TestCase
{
    public function testMigrationAndUniquenessInIsolatedTransactionalSchema(): void
    {
        $dsn = getenv('DATABASE_URL');
        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('DATABASE_URL is not available.');
        }
        $db = DriverManager::getConnection((new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql']))->parse($dsn));
        $db->beginTransaction();
        try {
            $schemaName = 'test_paid_room_' . bin2hex(random_bytes(6));
            $db->executeStatement('CREATE SCHEMA ' . $schemaName);
            $db->executeStatement('SET LOCAL search_path TO ' . $schemaName);
            $migration = new Version20270101120000($db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) {
                $db->executeStatement($query->getStatement());
            }
            $freeMigration = new Version20270101121000($db, new NullLogger());
            $freeMigration->up(new Schema());
            foreach ($freeMigration->getSql() as $query) {
                $db->executeStatement($query->getStatement());
            }
            $config = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../../src/Entity'], true);
            $config->setNamingStrategy(new UnderscoreNamingStrategy());
            $em = new EntityManager($db, $config);
            $metadata = array_map($em->getClassMetadata(...), [MerchantWallet::class, PaidRoom::class, RoomAdmission::class]);
            $mapped = (new SchemaTool($em))->getSchemaFromMetadata($metadata);
            self::assertTrue($mapped->getTable('room_admission')->hasIndex('uniq_room_admission_active'));
            $owner = str_repeat('a', 64);
            $buyer = str_repeat('b', 64);
            $db->insert('paid_room', ['owner_pubkey' => $owner, 'listing_coordinate' => '30402:' . $owner . ':free', 'group_reference' => 'public', 'price_sats' => 0, 'admission_terms' => '', 'active' => true]);
            $db->insert('paid_room', ['owner_pubkey' => $owner, 'listing_coordinate' => '30402:' . $owner . ':x', 'group_reference' => 'private', 'price_sats' => 100, 'admission_terms' => '', 'active' => true]);
            $room = (int) $db->lastInsertId();
            $base = ['room_id' => $room, 'buyer_pubkey' => $buyer, 'price_sats' => 100, 'encrypted_wallet_snapshot' => 'ciphertext', 'fulfilment_status' => 'awaiting', 'created_at' => '2027-01-01 00:00:00', 'receipt_status' => 'not_due'];
            $db->insert('room_admission', $base + ['payment_status' => 'pending', 'payment_hash' => str_repeat('c', 64)]);
            $db->createSavepoint('duplicate_attempt');
            try {
                $db->insert('room_admission', $base + ['payment_status' => 'creating']);
                self::fail('Concurrent active purchase was accepted.');
            } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
                $db->rollbackSavepoint('duplicate_attempt');
            }
            $db->executeStatement("UPDATE room_admission SET payment_status = 'expired'");
            $db->insert('room_admission', $base + ['payment_status' => 'creating']);
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM room_admission'));
        } finally {
            $db->rollBack();
            $db->close();
        }
    }
}
