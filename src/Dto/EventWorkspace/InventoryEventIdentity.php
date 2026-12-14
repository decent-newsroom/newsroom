<?php

declare(strict_types=1);

namespace App\Dto\EventWorkspace;

/** Signed revision fields needed for inventory authorization and NIP-09. */
interface InventoryEventIdentity
{
    public function getId(): string;
    public function getPubkey(): string;
    public function getCreatedAt(): int;
    public function getKind(): int;
    /** First signed d value, empty when absent, null when malformed. */
    public function getSignedIdentifier(): ?string;
}
