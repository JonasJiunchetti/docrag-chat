<?php

namespace App\Http\Controllers;

use App\Exceptions\AiProviderMisconfigured;
use App\Exceptions\AiProviderUnavailable;
use App\Http\Requests\StoreMessageRequest;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\ChatService;
use Generator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\StreamedEvent;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Streams an answer as server-sent events: `delta` {text}, then `done` {message} or `error` {message}.
 */
class MessageController extends Controller
{
    public const BUSY = 'The assistant is busy right now. Try again in a minute.';

    public const MISCONFIGURED = 'The assistant is not configured correctly. Tell an administrator.';

    public const FAILED = 'Something went wrong while answering. Try again.';

    public function __construct(private readonly ChatService $chat) {}

    public function store(StoreMessageRequest $request, Conversation $conversation): StreamedResponse|JsonResponse
    {
        $answer = $this->chat->answer($conversation, $request->question());

        // Run retrieval and wait for the first delta here, so a failure before anything
        // was streamed can still be a plain JSON 503 (FR-10).
        try {
            $answer->current();
        } catch (AiProviderUnavailable|AiProviderMisconfigured $e) {
            return response()->json(['message' => $this->readable($e)], 503);
        }

        return response()->eventStream(fn () => $this->events($answer), endStreamWith: null);
    }

    /**
     * @param  Generator<int, string, mixed, Message>  $answer  already started
     * @return Generator<int, StreamedEvent>
     */
    private function events(Generator $answer): Generator
    {
        try {
            while ($answer->valid()) {
                yield new StreamedEvent('delta', ['text' => $answer->current()]);
                $answer->next();
            }

            yield new StreamedEvent('done', ['message' => (new MessageResource($answer->getReturn()))->resolve()]);
        } catch (Throwable $e) {
            if (! $e instanceof AiProviderUnavailable && ! $e instanceof AiProviderMisconfigured) {
                report($e);
            }

            yield new StreamedEvent('error', ['message' => $this->readable($e)]);
        }
    }

    private function readable(Throwable $e): string
    {
        return match (true) {
            $e instanceof AiProviderUnavailable => self::BUSY,
            $e instanceof AiProviderMisconfigured => self::MISCONFIGURED,
            default => self::FAILED,
        };
    }
}
