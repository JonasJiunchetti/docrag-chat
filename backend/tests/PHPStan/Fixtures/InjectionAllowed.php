<?php

namespace App\Http\Controllers\Fixtures;

use App\Http\Requests\LoginRequest;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Http\Request;

class InjectionAllowed
{
    public function __construct(private readonly UserService $users) {}

    public function action(LoginRequest $request, User $user, Request $plain): void {}
}
