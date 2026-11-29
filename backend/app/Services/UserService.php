<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\User;
use App\Repositories\SessionRepository;
use App\Repositories\UserRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * User management: accounts, passwords and (de)activation.
 */
class UserService
{
    public function __construct(private readonly UserRepository $users, private readonly SessionRepository $sessions) {}

    /**
     * @return Collection<int, User>
     */
    public function all(): Collection
    {
        return $this->users->allByName();
    }

    public function create(string $name, string $email, string $password, UserRole $role): User
    {
        $user = new User(['name' => $name, 'email' => $email, 'password' => $password]);
        $user->role = $role;

        return $this->users->save($user);
    }

    public function update(User $user, string $name, string $email, UserRole $role): User
    {
        $user->fill(['name' => $name, 'email' => $email]);
        $user->role = $role;

        return $this->users->save($user);
    }

    /**
     * An admin sets another user's password. Sanctum's AuthenticateSession rejects the
     * user's sessions once the password hash changes.
     */
    public function resetPassword(User $user, string $password): User
    {
        $user->fill(['password' => $password]);

        return $this->users->save($user);
    }

    /**
     * A user changes their own password; their other sessions end, the current one stays.
     */
    public function changePassword(User $user, string $password): User
    {
        $this->resetPassword($user, $password);

        Auth::guard('web')->logoutOtherDevices($password);

        return $user;
    }

    /**
     * @throws ValidationException when an admin tries to deactivate themselves
     */
    public function deactivate(User $user, User $actor): User
    {
        if ($user->is($actor)) {
            throw ValidationException::withMessages([
                'user' => 'You cannot deactivate your own account.',
            ]);
        }

        $user->forceFill(['deactivated_at' => now()]);
        $this->users->save($user);

        // Belt and braces with EnsureUserIsActive: drop the stored sessions of the database driver.
        $this->sessions->deleteForUser($user->id);

        return $user;
    }

    public function reactivate(User $user): User
    {
        $user->forceFill(['deactivated_at' => null]);

        return $this->users->save($user);
    }
}
