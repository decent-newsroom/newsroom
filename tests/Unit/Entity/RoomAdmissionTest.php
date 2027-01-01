<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\PaidRoom;
use App\Entity\RoomAdmission;
use PHPUnit\Framework\TestCase;

final class RoomAdmissionTest extends TestCase
{
    private function admission(): RoomAdmission
    {
        $owner = str_repeat('a', 64);
        $room = new PaidRoom($owner, '30402:' . $owner . ':salon', 'cordn1private', 5000, 'Manual approval.');
        return new RoomAdmission($room, str_repeat('b', 64), 5000, 'encrypted-wallet-snapshot');
    }

    public function testSettlementIsIdempotentAndDoesNotApproveMembership(): void
    {
        $admission = $this->admission();
        $admission->attachInvoice('lnbc-invoice', str_repeat('c', 64), new \DateTimeImmutable('+1 hour'));
        $when = new \DateTimeImmutable('2027-01-01T10:00:00Z');
        $admission->markSettled($when);
        $admission->markSettled(new \DateTimeImmutable('2027-01-01T11:00:00Z'));
        self::assertSame($when, $admission->getSettledAt());
        self::assertSame('settled', $admission->getPaymentStatus());
        self::assertSame('awaiting', $admission->getFulfilmentStatus());
        self::assertSame('pending', $admission->getReceiptStatus());
        $admission->setFulfilmentStatus('approved');
        self::assertSame('approved', $admission->getFulfilmentStatus());
        self::assertSame('settled', $admission->getPaymentStatus());
    }

    public function testExpiredInvoiceCanStillRecordLateSettlement(): void
    {
        $admission = $this->admission();
        $admission->attachInvoice('lnbc-invoice', str_repeat('c', 64), new \DateTimeImmutable('+1 hour'));
        $admission->markExpired();
        $admission->markSettled(new \DateTimeImmutable(), true);
        self::assertSame('duplicate_settled', $admission->getPaymentStatus());
        self::assertSame('lnbc-invoice', $admission->getInvoice());
        self::assertSame('encrypted-wallet-snapshot', $admission->getEncryptedWalletSnapshot());
    }

    public function testCannotMarkUnpaidAdmissionApproved(): void
    {
        $this->expectException(\LogicException::class);
        $this->admission()->setFulfilmentStatus('approved');
    }

    public function testPreparedReceiptCannotBeReplaced(): void
    {
        $admission = $this->admission();
        $admission->attachInvoice('lnbc-invoice', str_repeat('c', 64), new \DateTimeImmutable('+1 hour'));
        $admission->markSettled(new \DateTimeImmutable());
        $admission->prepareReceipt('encrypted-event');
        $this->expectException(\LogicException::class);
        $admission->prepareReceipt('another-event');
    }

    public function testReceiptCanBeDeferred(): void
    {
        $admission = $this->admission();
        $admission->attachInvoice('lnbc-invoice', str_repeat('c', 64), new \DateTimeImmutable('+1 hour'));
        $admission->markSettled(new \DateTimeImmutable());
        $admission->deferReceipt();
        self::assertSame('deferred', $admission->getReceiptStatus());
    }
}
