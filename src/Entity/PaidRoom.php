<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\PaidRoomRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: PaidRoomRepository::class)]
#[ORM\Table(name: 'paid_room')]
#[ORM\Index(name: 'idx_paid_room_owner', columns: ['owner_pubkey'])]
class PaidRoom
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64)]
    private string $ownerPubkey;

    #[ORM\Column(length: 512, unique: true)]
    private string $listingCoordinate;

    #[ORM\Column(type: Types::TEXT)]
    private string $groupReference;

    #[ORM\Column(type: Types::BIGINT)]
    private int $priceSats;

    #[ORM\Column(type: Types::TEXT)]
    private string $admissionTerms;

    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column(type: Types::TEXT)]
    private string $description = '';

    #[ORM\Column]
    private bool $active = true;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    public function __construct(string $ownerPubkey, string $listingCoordinate, string $groupReference, int $priceSats, string $admissionTerms, ?string $title = null, string $description = '')
    {
        if (!preg_match('/\A[0-9a-f]{64}\z/', $ownerPubkey)) {
            throw new \InvalidArgumentException('Invalid owner public key.');
        }
        $this->ownerPubkey = $ownerPubkey;
        $this->setListingCoordinate($listingCoordinate);
        $this->setGroupReference($groupReference);
        $this->setPriceSats($priceSats);
        $this->admissionTerms = $admissionTerms;
        $identifier = explode(':', $listingCoordinate, 3)[2] ?? 'room';
        $this->title = trim($title ?? '') !== '' ? trim($title) : $identifier;
        $this->description = $description;
    }

    public function getId(): ?int { return $this->id; }
    public function getOwnerPubkey(): string { return $this->ownerPubkey; }
    public function getListingCoordinate(): string { return $this->listingCoordinate; }
    public function getGroupReference(): string { return $this->groupReference; }
    public function getPriceSats(): int { return $this->priceSats; }
    public function getAdmissionTerms(): string { return $this->admissionTerms; }
    public function getTitle(): string { return $this->title; }
    public function getDescription(): string { return $this->description; }
    public function isActive(): bool { return $this->active; }
    public function setActive(bool $active): void { $this->active = $active; }
    public function getPublishedAt(): ?\DateTimeImmutable { return $this->publishedAt; }
    public function markPublished(?\DateTimeImmutable $publishedAt = null): void
    {
        $this->publishedAt = $publishedAt ?? new \DateTimeImmutable();
    }
    public function setAdmissionTerms(string $terms): void { $this->admissionTerms = $terms; }
    public function setTitle(string $title): void
    {
        $title = trim($title);
        if ($title === '' || strlen($title) > 255) {
            throw new \InvalidArgumentException('Invalid room title.');
        }
        $this->title = $title;
    }
    public function setDescription(string $description): void
    {
        if (strlen($description) > 10000) {
            throw new \InvalidArgumentException('Invalid room description.');
        }
        $this->description = $description;
    }
    public function setListingCoordinate(string $coordinate): void
    {
        if ($coordinate === '' || strlen($coordinate) > 512 || !str_starts_with($coordinate, '30402:' . $this->ownerPubkey . ':') || strlen($coordinate) <= 71) {
            throw new \InvalidArgumentException('Invalid listing coordinate.');
        }
        $this->listingCoordinate = $coordinate;
    }
    public function setGroupReference(string $reference): void
    {
        if (trim($reference) === '') {
            throw new \InvalidArgumentException('A group reference is required.');
        }
        $this->groupReference = $reference;
    }
    public function setPriceSats(int $priceSats): void
    {
        if ($priceSats < 0 || $priceSats > 2_100_000_000_000_000) {
            throw new \InvalidArgumentException('Invalid price.');
        }
        $this->priceSats = $priceSats;
    }
}
