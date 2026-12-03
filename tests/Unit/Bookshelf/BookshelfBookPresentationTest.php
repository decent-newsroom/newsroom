<?php

declare(strict_types=1);

namespace App\Tests\Unit\Bookshelf;

use App\Bookshelf\BookshelfBookPresentation;
use PHPUnit\Framework\TestCase;

final class BookshelfBookPresentationTest extends TestCase
{
    public function testItRecognizesAnIndexContainingOnlyNestedIndexes(): void
    {
        $pubkey = str_repeat('a', 64);
        $bookId = str_repeat('b', 64);
        $index = (object) [
            'id' => $bookId, 'kind' => 30040, 'pubkey' => $pubkey, 'created_at' => 10,
            'tags' => [['d', 'book'], ['a', '30040:' . $pubkey . ':part']],
        ];
        $book = (new BookshelfBookPresentation())->cardFromEvent($index, null);

        self::assertNotNull($book);
        self::assertSame(1, $book['chapterCount']);
    }

    public function testReaderPresentationCountsChaptersAndNestedIndexes(): void
    {
        $pubkey = str_repeat('a', 64);
        $index = (object) [
            'id' => str_repeat('b', 64), 'kind' => 30040, 'pubkey' => $pubkey, 'created_at' => 10,
            'tags' => [['d', 'book'], ['a', '30041:' . $pubkey . ':chapter'], ['a', '30040:' . $pubkey . ':part']],
        ];
        $book = (new BookshelfBookPresentation())->readerBookFromEvent($index);

        self::assertNotNull($book);
        self::assertSame('book', $book['title']);
        self::assertSame(2, $book['chapterCount']);
    }
}
