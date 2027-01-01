<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\MerchantWallet;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<MerchantWallet> */
final class MerchantWalletRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, MerchantWallet::class); }
    public function findByOwner(string $ownerPubkey): ?MerchantWallet
    {
        return $this->findOneBy(['ownerPubkey' => $ownerPubkey]);
    }
}
