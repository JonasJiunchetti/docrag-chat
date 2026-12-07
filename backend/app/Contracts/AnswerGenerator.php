<?php

namespace App\Contracts;

use App\DataTransferObjects\AnswerPrompt;
use App\Exceptions\AiProviderMisconfigured;
use App\Exceptions\AiProviderUnavailable;
use Generator;

/**
 * Writes an answer from a prompt, streaming it as it is generated. The only seam to the language model,
 * so M4 can swap in a local one (docs/foundations.md Part B "Answer generation").
 */
interface AnswerGenerator
{
    /**
     * Nothing is sent to the provider until the generator is first advanced.
     *
     * @return Generator<int, string, mixed, int|null> yields text deltas; returns the tokens used, when the provider reports them
     *
     * @throws AiProviderUnavailable when the provider fails temporarily (rate limit, 5xx, network), before or during the stream
     * @throws AiProviderMisconfigured when the provider rejects the API key
     */
    public function stream(AnswerPrompt $prompt): Generator;
}
