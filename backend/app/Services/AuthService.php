<?php

namespace App\Services;

use App\Repositories\UserRepository;
use Illuminate\Support\Facades\Auth;

class AuthService
{
    public function __construct(private readonly UserRepository $users) {}

    /**
     * Attempt a session login. Unknown email, wrong password and a deactivated account
     * all fail the same way.
     */
    public function attempt(string $email, string $password): bool
    {
        return Auth::guard('web')->attempt([
            'email' => $email,
            'password' => $password,
            $this->users->onlyActive(),
        ]);
    }
}
