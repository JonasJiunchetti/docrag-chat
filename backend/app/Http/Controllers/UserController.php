<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Http\Requests\ResetUserPasswordRequest;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class UserController extends Controller
{
    public function __construct(private readonly UserService $users) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorizeFor($request, 'viewAny', User::class);

        return UserResource::collection($this->users->all());
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $data = $request->validated();

        $user = $this->users->create($data['name'], $data['email'], $data['password'], UserRole::from($data['role']));

        return (new UserResource($user))->response()->setStatusCode(201);
    }

    public function update(UpdateUserRequest $request, User $user): UserResource
    {
        $data = $request->validated();

        return new UserResource($this->users->update($user, $data['name'], $data['email'], UserRole::from($data['role'])));
    }

    public function resetPassword(ResetUserPasswordRequest $request, User $user): Response
    {
        $this->users->resetPassword($user, $request->validated('password'));

        return response()->noContent();
    }

    public function deactivate(Request $request, User $user): UserResource
    {
        $this->authorizeFor($request, 'deactivate', $user);

        return new UserResource($this->users->deactivate($user, $request->user()));
    }

    public function reactivate(Request $request, User $user): UserResource
    {
        $this->authorizeFor($request, 'reactivate', $user);

        return new UserResource($this->users->reactivate($user));
    }

    private function authorizeFor(Request $request, string $ability, User|string $target): void
    {
        abort_unless($request->user()->can($ability, $target), 403);
    }
}
