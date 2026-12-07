<?php

namespace App\Policies;

use App\Models\Conversation;
use App\Models\User;

/**
 * A conversation belongs to the user who started it; nobody else can see or use it, admins included.
 */
class ConversationPolicy
{
    public function view(User $user, Conversation $conversation): bool
    {
        return $this->owns($user, $conversation);
    }

    public function addMessage(User $user, Conversation $conversation): bool
    {
        return $this->owns($user, $conversation);
    }

    public function delete(User $user, Conversation $conversation): bool
    {
        return $this->owns($user, $conversation);
    }

    private function owns(User $user, Conversation $conversation): bool
    {
        return $conversation->user_id === $user->id;
    }
}
