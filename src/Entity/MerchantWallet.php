<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\MerchantWalletRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: MerchantWalletRepository::class)]
#[ORM\Table(name: 'merchant_wallet')]
class MerchantWallet
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64, unique: true)]
    private string $ownerPubkey;

    /** Authenticated ciphertext, never the plaintext NWC URI. */
    #[ORM\Column(type: Types::TEXT)]
    private string $encryptedCredentials;

    #[ORM\Column(length: 24)]
    private string $connectionStatus;

    public function __construct(string $ownerPubkey, string $encryptedCredentials, string $connectionStatus = 'pending')
    {
        if (!preg_match('/\A[0-9a-f]{64}\z/', $ownerPubkey) || $encryptedCredentials === '') {
            throw new \InvalidArgumentException('Invalid merchant wallet.');
        }
        $this->ownerPubkey = $ownerPubkey;
        $this->encryptedCredentials = $encryptedCredentials;
        $this->setConnectionStatus($connectionStatus);
    }

    public function getId(): ?int { return $this->id; }
    public function getOwnerPubkey(): string { return $this->ownerPubkey; }
    public function getEncryptedCredentials(): string { return $this->encryptedCredentials; }
    public function getConnectionStatus(): string { return $this->connectionStatus; }
    public function setEncryptedCredentials(string $encryptedCredentials): void
    {
        if ($encryptedCredentials === '') {
            throw new \InvalidArgumentException('Encrypted credentials cannot be empty.');
        }
        $this->encryptedCredentials = $encryptedCredentials;
    }
    public function setConnectionStatus(string $status): void
    {
        if (!in_array($status, ['pending', 'connected', 'disconnected', 'error'], true)) {
            throw new \InvalidArgumentException('Invalid wallet status.');
        }
        $this->connectionStatus = $status;
    }
}
