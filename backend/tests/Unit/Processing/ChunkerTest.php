<?php

use App\Services\Processing\Chunker;
use Tests\TestCase;

covers(Chunker::class);
uses(TestCase::class);

function words(int $count, string $prefix = 'word'): string
{
    return implode(' ', array_map(fn (int $i) => "{$prefix}{$i}", range(1, $count)));
}

it('returns no chunks for empty or whitespace input', function (string $text) {
    expect((new Chunker(100, 20))->chunk($text))->toBe([]);
})->with(['empty' => [''], 'spaces' => ["  \n\t \n"], 'form feeds' => ["\f\f"]]);

it('returns a short text as a single chunk at position 0', function () {
    $chunks = (new Chunker(100, 20))->chunk("  Hello world.\n");

    expect($chunks)->toHaveCount(1)
        ->and($chunks[0]->position)->toBe(0)
        ->and($chunks[0]->content)->toBe('Hello world.')
        ->and($chunks[0]->page)->toBeNull();
});

it('keeps chunks within the target size and numbers them in order', function () {
    $chunks = (new Chunker(100, 20))->chunk(words(200));

    expect(count($chunks))->toBeGreaterThan(5);
    foreach ($chunks as $i => $chunk) {
        expect($chunk->position)->toBe($i)
            ->and(strlen($chunk->content))->toBeLessThanOrEqual(100);
    }
});

it('covers every word of the source in order, with chunks overlapping', function () {
    $source = words(300);
    $chunks = (new Chunker(120, 30))->chunk($source);

    $cursor = 0;
    $seen = [];
    foreach ($chunks as $chunk) {
        $at = strpos($source, $chunk->content, $cursor);
        expect($at)->not->toBeFalse('a chunk is a verbatim slice of the source, after the previous one starts');
        expect($at)->toBeGreaterThanOrEqual($cursor);
        // Overlap: this chunk starts before the previous one ended.
        $cursor = $at + 1;
        foreach (explode(' ', $chunk->content) as $w) {
            $seen[$w] = true;
        }
    }

    expect(array_keys($seen))->toHaveCount(300);
});

it('prefers paragraph boundaries', function () {
    $first = words(20, 'a');
    $second = words(20, 'b');
    $chunks = (new Chunker(100, 20))->chunk("{$first}\n\n{$second}");

    expect($chunks[0]->content)->toBe($first)
        ->and($chunks[1]->content)->toStartWith('a');
});

it('prefers sentence boundaries over word boundaries', function () {
    $text = 'First sentence is right here and ends now. Second sentence goes on and on for a while without stopping at all';
    $chunks = (new Chunker(80, 10))->chunk($text);

    expect($chunks[0]->content)->toEndWith('ends now.');
});

it('hard-cuts a single word longer than the target size without splitting characters', function () {
    $chunks = (new Chunker(50, 10))->chunk(str_repeat('ç', 120));

    expect(count($chunks))->toBeGreaterThan(2);
    foreach ($chunks as $chunk) {
        expect(mb_check_encoding($chunk->content, 'UTF-8'))->toBeTrue()
            ->and(strlen($chunk->content))->toBeLessThanOrEqual(50);
    }
    // No text is lost: all the characters are still there.
    expect(mb_strlen(implode('', array_map(fn ($c) => $c->content, $chunks))))->toBeGreaterThanOrEqual(120);
});

it('keeps accented text valid', function () {
    $chunks = (new Chunker(60, 10))->chunk(str_repeat('Informação e coração. ', 20));

    foreach ($chunks as $chunk) {
        expect(mb_check_encoding($chunk->content, 'UTF-8'))->toBeTrue();
    }
});

it('records the page each chunk starts on and never goes backwards', function () {
    $pages = [words(40, 'one'), words(40, 'two'), words(40, 'three')];
    $chunks = (new Chunker(100, 20))->chunk(implode("\f", $pages)."\f", paginated: true);

    $previous = 1;
    foreach ($chunks as $chunk) {
        expect($chunk->page)->toBeGreaterThanOrEqual($previous);
        $previous = $chunk->page;

        // A chunk that opens with a page's first word starts on that page.
        foreach (['one' => 1, 'two' => 2, 'three' => 3] as $prefix => $page) {
            if (str_starts_with($chunk->content, "{$prefix}1 ")) {
                expect($chunk->page)->toBe($page);
            }
        }
    }
    expect(collect($chunks)->pluck('page')->unique()->values()->all())->toBe([1, 2, 3]);
});

it('leaves the page empty when the text is not paginated', function () {
    $chunks = (new Chunker(100, 20))->chunk(words(60));

    expect(collect($chunks)->pluck('page')->unique()->all())->toBe([null]);
});

it('strips NUL bytes and normalizes line endings', function () {
    $chunks = (new Chunker(100, 20))->chunk("a\0b\r\nc\rd");

    expect($chunks[0]->content)->toBe("ab\nc\nd");
});

/**
 * @return list<string>
 */
function chunkContents(Chunker $chunker, string $text): array
{
    return array_map(fn ($chunk) => $chunk->content, $chunker->chunk($text));
}

it('uses a 1200 byte target by default', function () {
    // A word boundary at byte 1199 is inside a 1200 byte target, but not inside a 1199 byte one.
    $short = str_repeat('a', 700).' '.str_repeat('b', 498).' '.str_repeat('c', 300);
    // A word boundary at byte 1200 is outside a 1200 byte target, but inside a 1201 byte one.
    $long = str_repeat('a', 700).' '.str_repeat('b', 499).' '.str_repeat('c', 300);

    expect(chunkContents(new Chunker, $short)[0])->toBe(str_repeat('a', 700).' '.str_repeat('b', 498))
        ->and(chunkContents(new Chunker, $long)[0])->toBe(str_repeat('a', 700));
});

it('uses 200 bytes of overlap by default', function () {
    // Whitespace 201 bytes before the end of the first chunk is out of reach of a 200 byte overlap.
    $outside = str_repeat('a', 998).' '.str_repeat('b', 200).' '.str_repeat('c', 300);
    // Whitespace 200 bytes before the end of the first chunk is the very edge of it.
    $edge = str_repeat('a', 999).' '.str_repeat('b', 199).' '.str_repeat('c', 300);

    expect(chunkContents(new Chunker, $outside)[1])->toBe(str_repeat('c', 300))
        ->and(chunkContents(new Chunker, $edge)[1])->toBe(str_repeat('b', 199).' '.str_repeat('c', 300));
});

it('builds itself from the documents config, which may hold strings', function () {
    config(['documents.chunk_size' => '20', 'documents.chunk_overlap' => '4']);

    expect(chunkContents(Chunker::fromConfig(), "aaaaaaaaaa\n\nbbbb cccc dddd"))
        ->toBe(['aaaaaaaaaa', 'bbbb cccc dddd']);
});

it('keeps a text whose length is exactly the target size in one chunk', function () {
    expect(chunkContents(new Chunker(14, 4), 'aaaa bbbb cccc'))->toBe(['aaaa bbbb cccc'])
        ->and(chunkContents(new Chunker(20, 4), 'aaaa bbbb cccc '))->toBe(['aaaa bbbb cccc']);
});

it('cuts at a paragraph break only from the middle of the target size on', function () {
    // size 20, so a break must sit at byte 10 or later.
    expect(chunkContents(new Chunker(20, 4), "aaaaaaaaa\n\nbbbb cccc dddd eeee"))->toBe(["aaaaaaaaa\n\nbbbb", 'cccc dddd eeee'])
        ->and(chunkContents(new Chunker(20, 4), "aaaaaaaaaa\n\nbbbb cccc dddd"))->toBe(['aaaaaaaaaa', 'bbbb cccc dddd']);
});

it('cuts after a sentence end only from the middle of the target size on', function () {
    expect(chunkContents(new Chunker(20, 4), 'aaaaaaaa. bbbb cccc dddd'))->toBe(['aaaaaaaa. bbbb cccc', 'dddd'])
        ->and(chunkContents(new Chunker(20, 4), 'aaaaaaaaa. bbbb cccc dddd'))->toBe(['aaaaaaaaa.', 'bbbb cccc dddd']);
});

it('ends a chunk right after the punctuation of a sentence end', function () {
    // The offset of the sentence end has three digits and the punctuation one byte, so a wrong length shows.
    expect(chunkContents(new Chunker(200, 0), str_repeat('a', 100).'. '.str_repeat('b', 150)))
        ->toBe([str_repeat('a', 100).'.', str_repeat('b', 150)]);
});

it('cuts at a word boundary only from the middle of the target size on, else in the word', function () {
    expect(chunkContents(new Chunker(20, 4), 'aaaaaaaaaa '.str_repeat('b', 21)))->toBe(['aaaaaaaaaa', str_repeat('b', 20), 'b'])
        ->and(chunkContents(new Chunker(20, 4), 'aaaaaaaaa '.str_repeat('b', 21)))->toBe(['aaaaaaaaa bbbbbbbbbb', str_repeat('b', 11)]);
});

it('drops a trailing run of whitespace instead of making an empty chunk', function () {
    expect(chunkContents(new Chunker(20, 4), "aaaa bbbb cccc \n\t \n"))->toBe(['aaaa bbbb cccc'])
        ->and(chunkContents(new Chunker(10, 2), "\x0B"))->toBe([]);
});

it('moves forward one character at a time when the target is one byte', function () {
    expect(chunkContents(new Chunker(1, 0), 'abc'))->toBe(['a', 'b', 'c']);
});

it('overlaps by whole words and still advances when the overlap is larger than a chunk', function () {
    expect(chunkContents(new Chunker(12, 20), 'aa bb cc dd ee ff gg hh'))
        ->toBe(['aa bb cc dd', 'bb cc dd ee', 'cc dd ee ff', 'dd ee ff gg', 'ee ff gg hh']);
});

it('starts each chunk on a word boundary, overlapping by about the configured bytes', function () {
    $text = 'alpha beta gamma delta epsilon zeta eta theta iota kappa lambda mu nu xi omicron pi rho sigma tau';

    expect(chunkContents(new Chunker(30, 10), $text))
        ->toBe(['alpha beta gamma delta', 'delta epsilon zeta eta theta', 'eta theta iota kappa lambda', 'lambda mu nu xi omicron pi', 'pi rho sigma tau'])
        ->and(chunkContents(new Chunker(25, 8), $text))
        ->toBe(['alpha beta gamma delta', 'delta epsilon zeta eta', 'eta theta iota kappa', 'kappa lambda mu nu xi', 'nu xi omicron pi rho', 'pi rho sigma tau']);
});

it('backs a hard cut up to the start of a character', function () {
    expect(chunkContents(new Chunker(5, 0), str_repeat('ç', 6)))->toBe(['çç', 'çç', 'çç']);
});

it('never cuts a character in two when the target allows whole characters, whatever their width', function (int $size, int $overlap) {
    $text = str_repeat('aç€😀', 25);
    $chunks = chunkContents(new Chunker($size, $overlap), $text);

    expect($chunks)->not->toBeEmpty();
    foreach ($chunks as $content) {
        expect(mb_check_encoding($content, 'UTF-8'))->toBeTrue()
            ->and(strlen($content))->toBeLessThanOrEqual($size);
    }
    // Together the chunks still hold every character.
    expect(mb_strlen(implode('', $chunks)))->toBeGreaterThanOrEqual(mb_strlen($text));
})->with(fn () => collect(range(4, 13))->flatMap(fn (int $size) => [[$size, 0], [$size, 3]])->all());

it('splits a character wider than the target, rather than loop, and loses nothing', function () {
    expect(chunkContents(new Chunker(1, 0), 'éé'))->toBe(["\xC3", "\xA9", "\xC3", "\xA9"])
        ->and(chunkContents(new Chunker(2, 0), '€'))->toBe(["\xE2", "\x82\xAC"]);
});

it('starts on the page of a leading form feed', function () {
    $chunks = (new Chunker(200, 0))->chunk("\fSecond page", paginated: true);

    expect(collect($chunks)->map(fn ($c) => [$c->page, $c->content])->all())->toBe([[2, 'Second page']]);
});

it('gives every chunk the page its first character is on', function (int $size, int $overlap) {
    // Pages of a few tokens each, ending in one-letter tokens so page boundaries sit right next to chunk starts.
    $pages = [];
    $token = 0;
    foreach (range(1, 40) as $page) {
        $tokens = [];
        foreach (range(1, 2 + $page % 5) as $_) {
            $tokens[] = 't'.$token++;
        }
        $pages[] = implode(' ', $tokens).($page % 3 === 0 ? ' a' : ' b'.$page);
    }
    $source = implode("\f", $pages);
    $flat = str_replace("\f", "\n", $source);

    $chunks = (new Chunker($size, $overlap))->chunk($source, paginated: true);

    $cursor = 0;
    foreach ($chunks as $chunk) {
        $at = strpos($flat, $chunk->content, $cursor);
        expect($at)->not->toBeFalse();
        $expectedPage = 1 + substr_count(substr($source, 0, $at), "\f");
        expect($chunk->page)->toBe($expectedPage, "chunk at byte {$at} (size {$size}, overlap {$overlap})");
        $cursor = $at + 1;
    }
    expect(max(array_map(fn ($chunk) => $chunk->page, $chunks)))->toBeGreaterThanOrEqual(39);
})->with(fn () => collect(range(14, 40))->flatMap(fn (int $size) => [[$size, 0], [$size, 5], [$size, 12]])->all());
