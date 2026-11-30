<?php

use App\Services\Processing\Chunker;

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
