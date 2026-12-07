<?php

namespace App\Services;

use App\Contracts\AnswerGenerator;
use App\Exceptions\AiProviderMisconfigured;
use App\Exceptions\AiProviderUnavailable;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Repositories\ConversationRepository;
use App\Services\Chat\CitationParser;
use App\Services\Chat\PromptBuilder;
use Generator;
use Illuminate\Support\Facades\Log;

/**
 * Answers questions from the documents, with citations (specs/features/006-chat-with-cited-answers.md).
 * Logs counts, tokens and duration only, never the question, the answer or the passages.
 */
class ChatService
{
    private const TITLE_MAX_CHARS = 80;

    public function __construct(private readonly PassageRetriever $retriever, private readonly AnswerGenerator $generator, private readonly PromptBuilder $prompts, private readonly CitationParser $citations, private readonly ConversationRepository $conversations) {}

    public function startConversation(User $owner, string $question): Conversation
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $question));
        if (mb_strlen($title) > self::TITLE_MAX_CHARS) {
            $title = rtrim(mb_substr($title, 0, self::TITLE_MAX_CHARS - 1)).'…';
        }

        return $this->conversations->create($owner, $title);
    }

    /**
     * Streams the answer as text deltas. The question and the answer are saved together only
     * when the answer is complete; a failure or an abandoned stream saves nothing.
     *
     * @return Generator<int, string, mixed, Message> returns the saved assistant message
     *
     * @throws AiProviderUnavailable when a provider is temporarily unavailable
     * @throws AiProviderMisconfigured when a provider rejects the API key
     */
    public function answer(Conversation $conversation, string $question): Generator
    {
        $started = hrtime(true);
        $history = $this->conversations->recentExchanges($conversation, (int) config('chat.history_turns'));

        // A follow-up such as "and for contractors?" only finds passages together with the question before it.
        $searchText = $history === [] ? $question : end($history)->question."\n".$question;

        try {
            $passages = $this->retriever->retrieve($searchText);
            $prompt = $this->prompts->build($question, $passages, $history);

            $stream = $this->generator->stream($prompt);
            $text = '';
            foreach ($stream as $delta) {
                $text .= $delta;
                yield $delta;
            }
            $tokens = $stream->getReturn();
        } catch (AiProviderUnavailable|AiProviderMisconfigured $e) {
            Log::warning('chat.answer.failed', [
                'conversation_id' => $conversation->id,
                'user_id' => $conversation->user_id,
                'error' => class_basename($e),
                'status' => $e->status,
                'duration_ms' => $this->since($started),
            ]);

            throw $e;
        }

        $parsed = $this->citations->parse($text, $prompt->passages);
        $message = $this->conversations->saveExchange($conversation, $question, $parsed);

        Log::info('chat.answer.finished', [
            'conversation_id' => $conversation->id,
            'user_id' => $conversation->user_id,
            'passages' => count($prompt->passages),
            'citations' => count($parsed->citations),
            'not_found' => $parsed->notFound,
            'tokens' => $tokens,
            'duration_ms' => $this->since($started),
        ]);

        return $message;
    }

    private function since(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
