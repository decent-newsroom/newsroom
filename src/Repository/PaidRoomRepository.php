<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PaidRoom;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<PaidRoom> */
final class PaidRoomRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, PaidRoom::class); }
    public function findByCoordinate(string $coordinate): ?PaidRoom
    {
        return $this->findOneBy(['listingCoordinate' => $coordinate]);
    }

    /** @return list<PaidRoom> */
    public function findMarketplaceListings(): array
    {
        return $this->findBy(['active' => true], ['publishedAt' => 'DESC', 'id' => 'DESC']);
    }
}
