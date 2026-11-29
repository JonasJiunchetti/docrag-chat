<?php

namespace App\Repositories;

use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The only place that queries the users table.
 */
class UserRepository
{
    /**
     * @return Collection<int, User>
     */
    public function allByName(): Collection
    {
        return User::query()->orderBy('name')->orderBy('id')->get();
    }

    public function save(User $user): User
    {
        $user->save();

        return $user;
    }

    /**
     * A credentials constraint for the auth guard: deactivated users are never found.
     *
     * @return Closure(Builder<User>): mixed
     */
    public function onlyActive(): Closure
    {
        return fn (Builder $query) => $query->whereNull('deactivated_at');
    }
}
