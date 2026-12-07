<?php

namespace App\Clients;

use App\Clients\Concerns\ReadsProviderStatus;
use App\Contracts\AnswerGenerator;
use App\DataTransferObjects\AnswerPrompt;
use App\DataTransferObjects\Exchange;
use App\Exceptions\AiProviderMisconfigured;
use App\Exceptions\AiProviderUnavailable;
use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Exceptions\FailoverableException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\StreamErrorException;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Throwable;

/**
 * Streams answers from Groq (openai/gpt-oss-120b by default) through laravel/ai
 * (docs/foundations.md Part B "Answer generation"). Provider failures become the app's two typed
 * exceptions; the raw provider error never leaves this class except as the exception's cause.
 */
class GroqAnswerGenerator implements AnswerGenerator
{
    use ReadsProviderStatus;

    public function stream(AnswerPrompt $prompt): Generator
    {
        $agent = new GroqAnswerAgent($prompt->instructions, $this->messages($prompt->history));
        $usage = null;

        try {
            $events = $agent->stream($prompt->input, provider: 'groq', model: (string) config('chat.answer_model'));

            foreach ($events as $event) {
                if ($event instanceof TextDelta && $event->delta !== '') {
                    yield $event->delta;
                } elseif ($event instanceof StreamEnd) {
                    $usage = $usage === null ? $event->usage : $usage->add($event->usage);
                }
            }
        } catch (Throwable $e) {
            throw $this->translate($e);
        }

        return $usage instanceof TextUsage && ($usage->inputTokens + $usage->outputTokens) > 0
            ? $usage->inputTokens + $usage->outputTokens
            : null;
    }

    /**
     * @param  list<Exchange>  $history
     * @return list<UserMessage|AssistantMessage>
     */
    private function messages(array $history): array
    {
        $messages = [];
        foreach ($history as $exchange) {
            $messages[] = new UserMessage($exchange->question);
            $messages[] = new AssistantMessage($exchange->answer);
        }

        return $messages;
    }

    private function translate(Throwable $e): Throwable
    {
        $status = $this->providerStatus($e);

        if ($e instanceof InvalidApiKeyException || $status === 401 || $status === 403) {
            return AiProviderMisconfigured::because($e, $status);
        }

        // Rate limit, overload, connection failures, and errors Groq reports inside the stream (such as a
        // rate limit hit mid-answer) are all worth trying again later.
        $temporary = $e instanceof FailoverableException
            || $e instanceof StreamErrorException
            || $e instanceof ConnectionException
            || ($e instanceof RequestException && ($status === 429 || $e->response->serverError()));

        return $temporary ? AiProviderUnavailable::because($e, $status) : $e;
    }
}
