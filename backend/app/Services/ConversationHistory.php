<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\User;
use App\Repositories\ConversationRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * A user's past conversations: list, reopen and delete (specs/features/007-conversation-history.md).
 */
class ConversationHistory
{
    public const PER_PAGE = 50;

    public function __construct(private readonly ConversationRepository $conversations) {}

    /**
     * @return LengthAwarePaginator<int, Conversation>
     */
    public function list(User $owner): LengthAwarePaginator
    {
        return $this->conversations->pageFor($owner, self::PER_PAGE);
    }

    public function open(Conversation $conversation): Conversation
    {
        return $this->conversations->loadMessages($conversation);
    }

    /**
     * Deleting is permanent: there is no undo.
     */
    public function delete(Conversation $conversation): void
    {
        $this->conversations->delete($conversation);
    }
}
