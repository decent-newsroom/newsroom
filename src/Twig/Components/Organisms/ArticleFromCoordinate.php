<?php

namespace App\Twig\Components\Organisms;

use App\Entity\Article;
use App\Enum\KindsEnum;
use App\Repository\ArticleRepository;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

#[AsTwigComponent]
final class ArticleFromCoordinate
{
    public string $coordinate;
    public ?Article $article = null;
    public ?string $error = null;
    public array $authorsMetadata = [];
    public ?string $mag = null; // magazine slug (optional)
    public ?string $cat = null; // category slug (optional)
    public array $relayHints = [];

    /** Legacy prop retained for callers; mounting is always local-only. */
    public bool $autoFetch = false;

    /** Parsed coordinate parts – available for the placeholder when article is not found */
    public ?string $parsedKind = null;
    public ?string $parsedPubkey = null;
    public ?string $parsedSlug = null;

    public function __construct(
        private readonly ArticleRepository $articleRepository,
    ) {}

    public function mount($coordinate, bool $autoFetch = false, array $relayHints = [], ?string $mag = null): void
    {
        $this->coordinate = $coordinate;
        $this->autoFetch = $autoFetch;
        $this->relayHints = $relayHints;
        $this->mag = $mag;
        // Parse coordinate (format: kind:pubkey:slug)
        $parts = explode(':', $this->coordinate, 3);

        if (count($parts) !== 3) {
            $this->error = 'Invalid coordinate format. Expected kind:pubkey:slug';
            return;
        }

        [$kind, $pubkey, $slug] = $parts;

        $this->parsedKind = $kind;
        $this->parsedPubkey = $pubkey;
        $this->parsedSlug = $slug;

        // Validate kind is numeric
        if (!is_numeric($kind)) {
            $this->error = 'Invalid kind value in coordinate';
            return;
        }

        // Publication chapters are stored as Event entities and have their
        // own asynchronous relay-fetch flow. Do not look for them in the
        // Article table (or accidentally match an article with the same
        // pubkey and identifier).
        if ((int) $kind === KindsEnum::PUBLICATION_CONTENT->value) {
            return;
        }

        $article = $this->lookupArticle($pubkey, $slug);

        if ($article === null) {
            $this->error = 'Article not found';
            return;
        }

        $this->article = $article;
    }

    private function lookupArticle(string $pubkey, string $slug): ?Article
    {
        $qb = $this->articleRepository->createQueryBuilder('a');
        $qb->where('a.pubkey = :pubkey')
            ->andWhere('a.slug = :slug')
            ->setParameter('pubkey', $pubkey)
            ->setParameter('slug', $slug)
            ->orderBy('a.createdAt', \SortDirection::Descending)
            ->setMaxResults(1);

        return $qb->getQuery()->getOneOrNullResult();
    }
}
