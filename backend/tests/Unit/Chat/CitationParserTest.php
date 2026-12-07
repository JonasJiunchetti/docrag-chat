<?php

use App\DataTransferObjects\Passage;
use App\Services\Chat\CitationParser;

covers(CitationParser::class);

/**
 * Passages numbered 1..n as the prompt sends them.
 *
 * @return list<Passage>
 */
function sentPassages(int $count): array
{
    return $count === 0 ? [] : array_map(fn (int $n) => new Passage($n * 10, "Doc {$n}.pdf", $n, 0, "Passage {$n}.", 1 - $n / 100), range(1, $count));
}

it('renumbers citations by first appearance and rewrites every marker', function () {
    $parsed = (new CitationParser)->parse('See [3] and [1]. Again [3].', sentPassages(3));

    expect($parsed->text)->toBe('See [1] and [2]. Again [1].')
        ->and($parsed->notFound)->toBeFalse()
        ->and(array_map(fn ($c) => [$c->number, $c->documentId, $c->documentName, $c->page, $c->content], $parsed->citations))
        ->toBe([[1, 30, 'Doc 3.pdf', 3, 'Passage 3.'], [2, 10, 'Doc 1.pdf', 1, 'Passage 1.']]);
});

it('drops markers that point at no sent passage, with the space before them', function () {
    $parsed = (new CitationParser)->parse('It says so [7]. And this [2] [0].', sentPassages(5));

    expect($parsed->text)->toBe('It says so. And this [1].')
        ->and(array_column(array_map(fn ($c) => (array) $c, $parsed->citations), 'documentName'))->toBe(['Doc 2.pdf']);
});

it('is not found when no marker points at a sent passage', function (string $text, int $sent) {
    $parsed = (new CitationParser)->parse($text, sentPassages($sent));

    expect($parsed->citations)->toBe([])->and($parsed->notFound)->toBeTrue();
})->with([
    'only an unknown number' => ['It says so [7].', 5],
    'no markers' => ["The documents don't contain the answer.", 3],
    'no passages were sent' => ['Maybe [1].', 0],
]);

it('splits grouped markers and keeps each citation once', function () {
    $parsed = (new CitationParser)->parse('Both [2, 1] and [1,2,2].', sentPassages(2));

    expect($parsed->text)->toBe('Both [1][2] and [2][1].')->and($parsed->citations)->toHaveCount(2);
});

it('reads full-width brackets, with or without a suffix, and writes them back as [n]', function () {
    $parsed = (new CitationParser)->parse('See 【3】 and 【1†source】.', sentPassages(3));

    expect($parsed->text)->toBe('See [1] and [2].')
        ->and($parsed->notFound)->toBeFalse()
        ->and(array_column(array_map(fn ($c) => (array) $c, $parsed->citations), 'documentName'))->toBe(['Doc 3.pdf', 'Doc 1.pdf']);
});

it('splits grouped full-width markers', function () {
    $parsed = (new CitationParser)->parse('Both 【1, 2】 and 【2†L1-L5】.', sentPassages(2));

    expect($parsed->text)->toBe('Both [1][2] and [2].')->and($parsed->citations)->toHaveCount(2);
});

it('drops an invalid full-width marker with the space before it', function () {
    $parsed = (new CitationParser)->parse('It says so 【9】. And this 【1】.', sentPassages(2));

    expect($parsed->text)->toBe('It says so. And this [1].')->and($parsed->citations)->toHaveCount(1);
});

it('leaves Markdown links alone', function () {
    $parsed = (new CitationParser)->parse('See [1](https://example.com) and [1].', sentPassages(1));

    expect($parsed->text)->toBe('See [1](https://example.com) and [1].')->and($parsed->citations)->toHaveCount(1);
});

it('trims the answer', function () {
    expect((new CitationParser)->parse("\n  Yes [1].  \n", sentPassages(1))->text)->toBe('Yes [1].');
});

it('keeps the valid numbers of a group that also holds an invalid one', function () {
    $parsed = (new CitationParser)->parse('First [9, 1] then [0, 2, 8].', sentPassages(2));

    expect($parsed->text)->toBe('First [1] then [2].')->and($parsed->citations)->toHaveCount(2);
});

it('reads a number with leading zeros as the same passage', function () {
    $parsed = (new CitationParser)->parse('Twice [7] and [07].', sentPassages(7));

    expect($parsed->text)->toBe('Twice [1] and [1].')->and($parsed->citations)->toHaveCount(1);
});
