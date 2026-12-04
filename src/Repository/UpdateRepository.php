<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Update;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Update>
 */
class UpdateRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Update::class);
    }

    /**
     * @return Update[]
     */
    public function findRecentForUser(User $user, int $limit = 50, ?string $beforeId = null): array
    {
        $qb = $this->createQueryBuilder('n')
            ->andWhere('n.user = :user')
            ->setParameter('user', $user)
            ->orderBy('n.id', \SortDirection::Descending)
            ->setMaxResults($limit);

        if ($beforeId !== null) {
            $qb->andWhere('n.id < :beforeId')->setParameter('beforeId', $beforeId);
        }

        return $qb->getQuery()->getResult();
    }

    public function findPreviousPageCursor(User $user, string $beforeId, int $limit): ?string
    {
        // Include the current boundary, then skip the preceding page to find its cursor.
        $ids = $this->createQueryBuilder('n')
            ->select('n.id')
            ->andWhere('n.user = :user')
            ->andWhere('n.id >= :beforeId')
            ->setParameter('user', $user)
            ->setParameter('beforeId', $beforeId)
            ->orderBy('n.id', \SortDirection::Ascending)
            ->setFirstResult($limit)
            ->setMaxResults(1)
            ->getQuery()
            ->getSingleColumnResult();

        return isset($ids[0]) ? (string) $ids[0] : null;
    }

    public function countUnreadForUser(User $user): int
    {
        return (int) $this->createQueryBuilder('n')
            ->select('COUNT(n.id)')
            ->andWhere('n.user = :user')
            ->andWhere('n.readAt IS NULL')
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @return iterable<Update> */
    public function unreadForUser(User $user): iterable
    {
        return $this->createQueryBuilder('n')
            ->andWhere('n.user = :user')->andWhere('n.readAt IS NULL')
            ->setParameter('user', $user)->getQuery()->toIterable();
    }

    public function countUnseenForUser(User $user): int
    {
        return (int) $this->createQueryBuilder('n')
            ->select('COUNT(n.id)')
            ->andWhere('n.user = :user')
            ->andWhere('n.seenAt IS NULL')
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function markAllSeen(User $user): int
    {
        return (int) $this->createQueryBuilder('n')
            ->update()
            ->set('n.seenAt', ':now')
            ->andWhere('n.user = :user')
            ->andWhere('n.seenAt IS NULL')
            ->setParameter('now', new \DateTimeImmutable())
            ->setParameter('user', $user)
            ->getQuery()
            ->execute();
    }

    public function markAllRead(User $user): int
    {
        return (int) $this->createQueryBuilder('n')
            ->update()
            ->set('n.readAt', ':now')
            ->set('n.seenAt', 'COALESCE(n.seenAt, :now)')
            ->andWhere('n.user = :user')
            ->andWhere('n.readAt IS NULL')
            ->setParameter('now', new \DateTimeImmutable(), Types::DATETIME_IMMUTABLE)
            ->setParameter('user', $user)
            ->getQuery()
            ->execute();
    }

    public function existsForUserAndEvent(User $user, string $eventId): bool
    {
        return $this->findOneBy(['user' => $user, 'eventId' => $eventId]) !== null;
    }

    public function findForUser(User $user, string $id): ?Update
    {
        return $this->findOneBy(['id' => $id, 'user' => $user]);
    }
}
