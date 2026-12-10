<?php

namespace App\Services\Chat;

use App\DataTransferObjects\AnswerPrompt;
use App\DataTransferObjects\Exchange;
use App\DataTransferObjects\Passage;

/**
 * Builds the grounded prompt (specs/architecture.md "Prompt and token budget"): fixed instructions,
 * the numbered passages, the last exchanges of the conversation and the question. When the estimate
 * is over `chat.prompt_token_budget`, the oldest exchanges go first, then the lowest-scoring passages.
 */
class PromptBuilder
{
    public const INSTRUCTIONS = <<<'TEXT'
        You answer employees' questions using only the numbered passages from the company's documents that come with each question.

        Rules:
        - Use only the passages. Never use general knowledge and never guess.
        - Answer in the language of the question, even when the passages are in another language.
        - Start with the direct answer, then give the supporting detail.
        - Cite every statement with the number of the passage it comes from, in square brackets, such as [1] or [2][3].
        - If the passages do not contain the answer, say plainly that the documents don't contain it, and cite nothing.
        - Write the answer in Markdown.
        TEXT;

    /**
     * @param  list<Passage>  $passages  as retrieved
     * @param  list<Exchange>  $history  earlier exchanges of the conversation, oldest first
     */
    public function build(string $question, array $passages, array $history): AnswerPrompt
    {
        usort($passages, fn (Passage $a, Passage $b) => $b->score <=> $a->score);
        // array_slice($history, -0) keeps everything, so 0 turns needs its own branch.
        $turns = max(0, (int) config('chat.history_turns'));
        $history = $turns === 0 ? [] : array_slice($this->truncated($history), -$turns);

        $budget = (int) config('chat.prompt_token_budget');
        while ($this->estimate($question, $passages, $history) > $budget) {
            if ($history !== []) {
                array_shift($history);
            } elseif ($passages !== []) {
                array_pop($passages);
            } else {
                break; // a long question alone: sent as it is
            }
        }

        return new AnswerPrompt(self::INSTRUCTIONS, $history, $this->input($question, $passages), $passages);
    }

    /**
     * @param  list<Passage>  $passages
     */
    private function input(string $question, array $passages): string
    {
        if ($passages === []) {
            return "Passages: none. The documents contain nothing relevant to this question, so say that they don't contain the answer.\n\nQuestion: {$question}";
        }

        $blocks = [];
        foreach ($passages as $index => $passage) {
            $source = $passage->documentName.($passage->page === null ? '' : ", page {$passage->page}");
            $blocks[] = '['.($index + 1)."] ({$source})\n{$passage->content}";
        }

        return "Passages:\n\n".implode("\n\n", $blocks)."\n\nQuestion: {$question}";
    }

    /**
     * Earlier answers are cut to `chat.history_answer_max_chars` and lose their [n] markers,
     * which point at that answer's sources, not at this prompt's passages.
     *
     * @param  list<Exchange>  $history
     * @return list<Exchange>
     */
    private function truncated(array $history): array
    {
        $max = (int) config('chat.history_answer_max_chars');

        return array_map(function (Exchange $exchange) use ($max) {
            $answer = trim((string) preg_replace('/\s*\[\d+(?:\s*,\s*\d+)*\]/', '', $exchange->answer));

            return new Exchange($exchange->question, mb_strimwidth($answer, 0, $max, '…'));
        }, $history);
    }

    /**
     * @param  list<Passage>  $passages
     * @param  list<Exchange>  $history
     */
    private function estimate(string $question, array $passages, array $history): int
    {
        $chars = mb_strlen(self::INSTRUCTIONS) + mb_strlen($this->input($question, $passages));
        foreach ($history as $exchange) {
            $chars += mb_strlen($exchange->question) + mb_strlen($exchange->answer);
        }

        return (int) ceil($chars / max(1, (int) config('chat.chars_per_token')));
    }
}
