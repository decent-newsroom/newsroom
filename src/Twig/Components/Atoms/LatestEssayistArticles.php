<?php

declare(strict_types=1);

namespace App\Twig\Components\Atoms;

use App\Entity\User;
use App\Enum\RolesEnum;
use App\Service\Essayist\EssayistFeedService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

#[AsTwigComponent]
final class LatestEssayistArticles
{
    public int $limit = 2;
    public array $articles = [];
    public bool $unavailable = false;

    public function __construct(
        private readonly EssayistFeedService $feed,
        private readonly Security $security,
        private readonly LoggerInterface $logger,
    ) {}

    public function mount(): void
    {
        $viewer = $this->security->getUser();
        if (!$viewer instanceof User || (!in_array(RolesEnum::ESSAYIST_MEMBER->value, $viewer->getRoles(), true)
            && !in_array('ROLE_ADMIN', $viewer->getRoles(), true))) {
            return;
        }

        try {
            $data = $this->feed->latest($viewer, $this->limit);
            foreach ($data['articles'] as $card) {
                $meta = $data['authorsMetadata'][$card->pubkey] ?? null;
                $card->authorName = $meta?->display_name ?? $meta?->name ?? '';
            }
            $this->articles = $data['articles'];
        } catch (\Throwable $e) {
            $this->logger->warning('Essayist sidebar unavailable', ['error' => $e->getMessage()]);
            $this->unavailable = true;
        }
    }
}
