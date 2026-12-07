<?php

namespace App\DataTransferObjects;

/**
 * Everything the answer generator receives. Passage n of the prompt is $passages[n - 1].
 */
final readonly class AnswerPrompt
{
    /**
     * @param  list<Exchange>  $history  earlier exchanges, oldest first, answers already truncated
     * @param  list<Passage>  $passages  the passages sent, in the order they are numbered
     */
    public function __construct(public string $instructions, public array $history, public string $input, public array $passages) {}
}
