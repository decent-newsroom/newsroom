<?php

declare(strict_types=1);

namespace App\Twig\Components\Organisms;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Renders a feature-highlight promo banner for Essayist on the authenticated home feed.
 *
 * Hidden automatically when the current user is already an Essayist member.
 * Invites non-members to request access.
 *
 * Usage: <twig:Organisms:EssayistPromo />
 */
#[AsTwigComponent]
final class EssayistPromo
{
    public bool $isVisible = false;

    public function __construct(private readonly Security $security)
    {
    }

    public function mount(): void
    {
        $user = $this->security->getUser();

        if ($user instanceof User) {
            // Already a member — hide the promo entirely
            if (in_array('ROLE_ESSAYIST_MEMBER', $user->getRoles(), true)) {
                return;
            }

        }

        $this->isVisible = true;
    }
}
