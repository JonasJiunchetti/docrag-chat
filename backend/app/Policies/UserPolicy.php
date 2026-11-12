<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

/**
 * User management is admin-only; self-protection rules (422) live in the controller and requests.
 */
class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->isAdmin($user);
    }

    public function create(User $user): bool
    {
        return $this->isAdmin($user);
    }

    public function update(User $user, User $target): bool
    {
        return $this->isAdmin($user);
    }

    public function resetPassword(User $user, User $target): bool
    {
        return $this->isAdmin($user);
    }

    public function deactivate(User $user, User $target): bool
    {
        return $this->isAdmin($user);
    }

    public function reactivate(User $user, User $target): bool
    {
        return $this->isAdmin($user);
    }

    private function isAdmin(User $user): bool
    {
        return $user->role === UserRole::Admin;
    }
}
