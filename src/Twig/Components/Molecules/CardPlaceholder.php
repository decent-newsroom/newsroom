<?php

namespace App\Twig\Components\Molecules;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

#[AsTwigComponent]
final class CardPlaceholder
{
    public mixed $item;
    public string $heading = 'local_content.not_available';
    public string $description = 'bookshelf.reader_unavailable';
    public string $fetchLabel = 'card.placeholder.fetchArticle';
    public string $variant = '';
}
