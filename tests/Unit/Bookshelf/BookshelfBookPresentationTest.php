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

    /**
     * @dataProvider languageTags
     */
    public function testLanguageUsesOnlyNonEmptyIso6391Labels(array $labels, ?string $expected): void
    {
        $pubkey = str_repeat('a', 64);
        $index = (object) [
            'id' => str_repeat('b', 64), 'kind' => 30040, 'pubkey' => $pubkey, 'created_at' => 10,
            'tags' => array_merge([['d', 'book'], ['a', '30041:' . $pubkey . ':chapter']], $labels),
        ];
        $presentation = new BookshelfBookPresentation();
        $originalTags = $index->tags;

        $card = $presentation->cardFromEvent($index, null);
        $reader = $presentation->readerBookFromEvent($index);

        self::assertNotNull($card);
        self::assertNotNull($reader);
        self::assertSame($expected, $card['language']);
        self::assertSame($expected, $reader['language']);
        self::assertSame($originalTags, $index->tags);
    }

    public static function languageTags(): iterable
    {
        yield 'license before language' => [
            [['L', 'license'], ['l', 'Public Domain (US)', 'license'], ['L', 'ISO-639-1'], ['l', 'en', 'ISO-639-1']],
            'en',
        ];
        yield 'language before license without namespace declaration' => [
            [['l', 'fr', 'ISO-639-1'], ['l', 'Public Domain (US)', 'license']],
            'fr',
        ];
        yield 'license and unscoped label only' => [
            [['l', 'Public Domain (US)', 'license'], ['l', 'en'], ['L', 'ISO-639-1']],
            null,
        ];
        yield 'malformed and empty language labels' => [
            [null, ['l'], ['l', ['en'], 'ISO-639-1'], ['l', '   ', 'ISO-639-1'], ['l', ' de ', 'ISO-639-1'], ['l', 'en', 'ISO-639-1']],
            'de',
        ];
        yield 'different namespace' => [[['l', 'en', 'ISO-639-2']], null];
    }
}
