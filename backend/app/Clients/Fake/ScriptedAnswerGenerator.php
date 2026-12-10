<?php

namespace App\Clients\Fake;

use App\Contracts\AnswerGenerator;
use App\DataTransferObjects\AnswerPrompt;
use Generator;

/**
 * Runtime stand-in for the Groq answer generator, bound when `ai.driver` is `fake` (specs/features/009).
 * It makes no network call. With passages it streams a short answer that quotes the first sentence of
 * passage 1 and cites it with [1]; without passages it streams a "not found" sentence and no marker.
 * It has no spy or failure API.
 */
class ScriptedAnswerGenerator implements AnswerGenerator
{
    public function stream(AnswerPrompt $prompt): Generator
    {
        $deltas = $prompt->passages === []
            ? ["The documents don't ", 'contain the answer ', 'to that question.']
            : ['According to the documents, ', $this->firstSentence($prompt->passages[0]->content), ' [1]'];

        foreach ($deltas as $delta) {
            yield $delta;
        }

        return str_word_count(implode('', $deltas));
    }

    private function firstSentence(string $content): string
    {
        $sentences = preg_split('/(?<=[.!?])\s+/u', trim($content), 2);

        return trim($sentences[0] ?? '');
    }
}
