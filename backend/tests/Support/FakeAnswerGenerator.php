<?php

namespace Tests\Support;

use App\Contracts\AnswerGenerator;
use App\DataTransferObjects\AnswerPrompt;
use Generator;
use Throwable;

/**
 * Stand-in for the Groq answer generator; tests never call the real API.
 * Yields chosen chunks, then optionally throws, and records every prompt it received.
 */
class FakeAnswerGenerator implements AnswerGenerator
{
    /** @var list<AnswerPrompt> */
    public array $prompts = [];

    /** @var list<string> */
    private array $chunks = ['The answer.'];

    private ?Throwable $failure = null;

    private int $tokens = 42;

    public function answersWith(string ...$chunks): static
    {
        $this->chunks = array_values($chunks);

        return $this;
    }

    /**
     * Throw after the chosen chunks; with no chunks, it fails before streaming anything.
     */
    public function failsWith(Throwable $failure): static
    {
        $this->failure = $failure;

        return $this;
    }

    public function stream(AnswerPrompt $prompt): Generator
    {
        $this->prompts[] = $prompt;

        foreach ($this->chunks as $chunk) {
            yield $chunk;
        }

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->tokens;
    }
}
