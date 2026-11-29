<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdatePasswordRequest;
use App\Services\UserService;
use Illuminate\Http\Response;

class PasswordController extends Controller
{
    public function __construct(private readonly UserService $users) {}

    public function update(UpdatePasswordRequest $request): Response
    {
        $this->users->changePassword($request->user(), $request->string('password')->toString());

        return response()->noContent();
    }
}
