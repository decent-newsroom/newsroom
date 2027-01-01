<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PaidRoom;
use App\Entity\RoomAdmission;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<RoomAdmission> */
final class RoomAdmissionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, RoomAdmission::class); }

    public function findActiveForBuyer(PaidRoom $room, string $buyerPubkey): ?RoomAdmission
    {
        return $this->createQueryBuilder('a')->andWhere('a.room = :room')->andWhere('a.buyerPubkey = :buyer')
            ->andWhere('a.paymentStatus IN (:statuses)')->setParameter('room', $room)->setParameter('buyer', $buyerPubkey)
            ->setParameter('statuses', ['creating', 'pending', 'settled'])->getQuery()->getOneOrNullResult();
    }

    public function hasPaidForRoom(PaidRoom $room, string $buyerPubkey): bool
    {
        return (int) $this->createQueryBuilder('a')->select('COUNT(a.id)')
            ->andWhere('a.room = :room')->andWhere('a.buyerPubkey = :buyer')
            ->andWhere('a.paymentStatus IN (:statuses)')->setParameter('room', $room)
            ->setParameter('buyer', $buyerPubkey)->setParameter('statuses', ['settled', 'duplicate_settled'])
            ->getQuery()->getSingleScalarResult() > 0;
    }

    /** @return list<RoomAdmission> */
    public function findForBuyer(string $buyerPubkey): array
    {
        return $this->findBy(['buyerPubkey' => $buyerPubkey], ['createdAt' => 'DESC']);
    }

    /** @return list<RoomAdmission> */
    public function findPaidByBuyer(string $buyerPubkey): array
    {
        return $this->createQueryBuilder('a')->andWhere('a.buyerPubkey = :buyer')->andWhere('a.paymentStatus IN (:statuses)')
            ->setParameter('buyer', $buyerPubkey)->setParameter('statuses', ['settled', 'duplicate_settled'])
            ->orderBy('a.settledAt', 'DESC')->getQuery()->getResult();
    }

    /** @return list<RoomAdmission> */
    public function findPaidByOwner(string $ownerPubkey): array
    {
        return $this->createQueryBuilder('a')->join('a.room', 'r')->andWhere('r.ownerPubkey = :owner')
            ->andWhere('a.paymentStatus IN (:statuses)')->setParameter('owner', $ownerPubkey)
            ->setParameter('statuses', ['settled', 'duplicate_settled'])->orderBy('a.settledAt', 'DESC')->getQuery()->getResult();
    }

    /** @return list<RoomAdmission> */
    public function findReconciliationCandidates(int $limit = 100): array
    {
        return $this->createQueryBuilder('a')->addSelect('COALESCE(a.lastReconciledAt, a.createdAt) AS HIDDEN last_check')
            ->andWhere('a.paymentStatus IN (:statuses)')->andWhere('a.paymentHash IS NOT NULL')
            ->setParameter('statuses', ['pending', 'expired', 'failed'])->orderBy('last_check', 'ASC')->addOrderBy('a.id', 'ASC')
            ->setMaxResults(max(1, $limit))->getQuery()->getResult();
    }
}
