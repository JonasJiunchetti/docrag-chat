<?php

use App\DataTransferObjects\Exchange;
use App\DataTransferObjects\Passage;
use App\Services\Chat\PromptBuilder;
use Tests\TestCase;

covers(PromptBuilder::class);

// Prompt assembly and the token budget (specs/architecture.md "Prompt and token budget").
uses(TestCase::class);

function scoredPassage(float $score, string $content = 'Some passage text.', ?int $page = 2): Passage
{
    return new Passage(1, 'Handbook.pdf', $page, 0, $content, $score);
}

it('numbers the passages from the highest score and ends with the question', function () {
    $prompt = (new PromptBuilder)->build('How many holidays?', [scoredPassage(0.6, 'Low.'), scoredPassage(0.9, 'High.', null)], []);

    expect($prompt->instructions)->toBe(PromptBuilder::INSTRUCTIONS)
        ->and($prompt->input)->toBe("Passages:\n\n[1] (Handbook.pdf)\nHigh.\n\n[2] (Handbook.pdf, page 2)\nLow.\n\nQuestion: How many holidays?")
        ->and(array_map(fn (Passage $p) => $p->content, $prompt->passages))->toBe(['High.', 'Low.']);
});

it('tells the model there are no passages when retrieval found nothing', function () {
    $prompt = (new PromptBuilder)->build('Who won in 1998?', [], []);

    expect($prompt->passages)->toBe([])
        ->and($prompt->input)->toStartWith('Passages: none.')
        ->and($prompt->input)->toEndWith('Question: Who won in 1998?');
});

it('keeps the last exchanges, with earlier answers cut and without their markers', function () {
    config(['chat.history_turns' => 2, 'chat.history_answer_max_chars' => 20]);
    $history = [
        new Exchange('First?', 'One.'),
        new Exchange('Second?', 'Two [1].'),
        new Exchange('Third?', 'A rather long answer that goes on [1][2] and on.'),
    ];

    $prompt = (new PromptBuilder)->build('Fourth?', [scoredPassage(0.9)], $history);

    expect(array_map(fn (Exchange $e) => [$e->question, $e->answer], $prompt->history))
        ->toBe([['Second?', 'Two.'], ['Third?', 'A rather long answe…']]);
});

it('drops the oldest exchanges first, then the lowest-scoring passages, to fit the budget', function () {
    config(['chat.chars_per_token' => 1, 'chat.history_turns' => 3]);
    $passages = [scoredPassage(0.9, str_repeat('a', 100)), scoredPassage(0.7, str_repeat('b', 100)), scoredPassage(0.8, str_repeat('c', 100))];
    $history = [new Exchange('Q1?', str_repeat('x', 100)), new Exchange('Q2?', str_repeat('y', 100))];
    $builder = new PromptBuilder;
    $full = mb_strlen(PromptBuilder::INSTRUCTIONS) + mb_strlen($builder->build('Q?', $passages, [])->input);

    // Room for the passages and one exchange: the oldest exchange goes.
    config(['chat.prompt_token_budget' => $full + 110]);
    $prompt = $builder->build('Q?', $passages, $history);
    expect(array_map(fn (Exchange $e) => $e->question, $prompt->history))->toBe(['Q2?'])
        ->and($prompt->passages)->toHaveCount(3);

    // Not even room for all passages: no history, and the lowest score (0.7) goes.
    config(['chat.prompt_token_budget' => $full - 50]);
    $prompt = $builder->build('Q?', $passages, $history);
    expect($prompt->history)->toBe([])
        ->and(array_map(fn (Passage $p) => $p->score, $prompt->passages))->toBe([0.9, 0.8]);
});

it('still sends a question that is over the budget on its own', function () {
    config(['chat.prompt_token_budget' => 10]);

    $prompt = (new PromptBuilder)->build('A long question?', [scoredPassage(0.9)], [new Exchange('Q?', 'A.')]);

    expect($prompt->passages)->toBe([])->and($prompt->history)->toBe([])->and($prompt->input)->toEndWith('Question: A long question?');
});

it('trims earlier answers once their markers are gone', function () {
    $prompt = (new PromptBuilder)->build('Next?', [scoredPassage(0.9)], [new Exchange('Q?', "  Padded answer [1]  \n")]);

    expect($prompt->history[0]->answer)->toBe('Padded answer');
});

/**
 * The chars the prompt estimate sees for one passage and no history, and the prompt built under a given budget.
 *
 * @return array{int, Closure(int): int} [chars, passages kept under a token budget]
 */
function estimateProbe(string $padding): array
{
    $builder = new PromptBuilder;
    $passages = [scoredPassage(0.9)];
    $question = 'Q?'.$padding;
    $chars = mb_strlen(PromptBuilder::INSTRUCTIONS) + mb_strlen($builder->build($question, $passages, [])->input);
    $kept = function (int $budget) use ($builder, $passages, $question): int {
        config(['chat.prompt_token_budget' => $budget]);

        return count($builder->build($question, $passages, [])->passages);
    };

    return [$chars, $kept];
}

it('keeps everything when the estimate is exactly the budget and drops a passage one token under', function () {
    config(['chat.chars_per_token' => 1]);
    [$chars, $kept] = estimateProbe('');

    expect($kept($chars))->toBe(1)
        ->and($kept($chars - 1))->toBe(0);
});

it('estimates tokens as characters over chars_per_token, rounded up', function (int $remainder) {
    config(['chat.chars_per_token' => '4']);
    // Pad the question until the character count leaves the wanted remainder when divided by 4.
    $padding = '';
    while ((estimateProbe($padding)[0]) % 4 !== $remainder) {
        $padding .= 'x';
    }
    [$chars, $kept] = estimateProbe($padding);
    $tokens = intdiv($chars + 3, 4);

    expect($kept($tokens))->toBe(1)
        ->and($kept($tokens - 1))->toBe(0);
})->with([1, 2, 3, 0]);

it('treats a chars_per_token of zero as one character per token', function () {
    config(['chat.chars_per_token' => 0]);
    [$chars, $kept] = estimateProbe('');

    expect($kept($chars))->toBe(1)
        ->and($kept($chars - 1))->toBe(0);
 });

it('sends no earlier exchanges when history_turns is 0', function () {
    config(['chat.history_turns' => 0]);
    $history = [new Exchange('First?', 'One.'), new Exchange('Second?', 'Two.')];

    $prompt = (new PromptBuilder)->build('Third?', [scoredPassage(0.9)], $history);

    expect($prompt->history)->toBe([]);
});
