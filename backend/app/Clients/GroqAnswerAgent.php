<?php

namespace App\Clients;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Promptable;

/**
 * The laravel/ai agent behind GroqAnswerGenerator: fixed instructions, the earlier exchanges as
 * conversation messages, and the gpt-oss options from config/chat.php.
 */
final class GroqAnswerAgent implements Agent, Conversational, HasProviderOptions
{
    use Promptable;

    /**
     * @param  list<Message>  $history
     */
    public function __construct(private readonly string $instructions, private readonly array $history) {}

    public function instructions(): string
    {
        return $this->instructions;
    }

    /**
     * @return list<Message>
     */
    public function messages(): iterable
    {
        return $this->history;
    }

    /**
     * Sent as max_completion_tokens; reasoning tokens count against it.
     */
    public function maxTokens(): int
    {
        return (int) config('chat.answer_max_output_tokens');
    }

    /**
     * @return array<string, mixed>
     */
    public function providerOptions(Lab|string $provider): array
    {
        return ['reasoning_effort' => (string) config('chat.answer_reasoning_effort')];
    }
}
