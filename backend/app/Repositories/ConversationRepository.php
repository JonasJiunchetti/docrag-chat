<?php

namespace App\Repositories;

use App\DataTransferObjects\Exchange;
use App\DataTransferObjects\ParsedAnswer;
use App\Enums\MessageRole;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageCitation;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * The only place that queries the conversations, messages and message_citations tables.
 */
class ConversationRepository
{
    public function create(User $owner, string $title): Conversation
    {
        $conversation = new Conversation;
        $conversation->forceFill([
            'user_id' => $owner->id,
            'title' => $title,
            'last_message_at' => now(),
        ]);
        DB::transaction(fn () => $conversation->save());

        return $conversation;
    }

    /**
     * One page of the owner's conversations, most recent activity first.
     *
     * @return LengthAwarePaginator<int, Conversation>
     */
    public function pageFor(User $owner, int $perPage): LengthAwarePaginator
    {
        return Conversation::query()
            ->where('user_id', $owner->id)
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * Load every message in order, each with its citations, in one query per table.
     */
    public function loadMessages(Conversation $conversation): Conversation
    {
        return $conversation->load([
            'messages' => fn (HasMany $query) => $query->orderBy('id'),
            'messages.citations',
        ]);
    }

    /**
     * Permanently delete the conversation; its messages and citations go with it (FK cascade).
     */
    public function delete(Conversation $conversation): void
    {
        DB::transaction(fn () => $conversation->delete());
    }

    /**
     * The last exchanges of the conversation, oldest first.
     *
     * @return list<Exchange>
     */
    public function recentExchanges(Conversation $conversation, int $turns): array
    {
        if ($turns < 1) {
            return [];
        }

        $messages = Message::query()
            ->where('conversation_id', $conversation->id)
            ->orderByDesc('id')
            ->limit($turns * 2)
            ->get(['id', 'role', 'content'])
            ->reverse();

        $exchanges = [];
        $question = null;
        foreach ($messages as $message) {
            if ($message->role === MessageRole::User) {
                $question = $message->content;
            } elseif ($question !== null) {
                $exchanges[] = new Exchange($question, $message->content);
                $question = null;
            }
        }

        return $exchanges;
    }

    /**
     * Save a question and its answer together, with the answer's citations.
     *
     * @return Message the assistant message, with its citations loaded
     */
    public function saveExchange(Conversation $conversation, string $question, ParsedAnswer $answer): Message
    {
        return DB::transaction(function () use ($conversation, $question, $answer): Message {
            $now = now();

            $asked = new Message;
            $asked->forceFill([
                'conversation_id' => $conversation->id,
                'role' => MessageRole::User,
                'content' => $question,
            ])->save();

            $reply = new Message;
            $reply->forceFill([
                'conversation_id' => $conversation->id,
                'role' => MessageRole::Assistant,
                'content' => $answer->text,
                'not_found' => $answer->notFound,
            ])->save();

            if ($answer->citations !== []) {
                MessageCitation::query()->insert(array_map(fn ($citation) => [
                    'message_id' => $reply->id,
                    'number' => $citation->number,
                    'document_id' => $citation->documentId,
                    'document_name' => $citation->documentName,
                    'page' => $citation->page,
                    'content' => $citation->content,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $answer->citations));
            }

            $conversation->forceFill(['last_message_at' => $now])->save();

            return $reply->load('citations');
        });
    }
}
