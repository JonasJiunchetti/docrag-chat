<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Http\Requests\ResetUserPasswordRequest;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorizeFor($request, 'viewAny', User::class);

        return UserResource::collection(User::query()->orderBy('name')->orderBy('id')->get());
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $data = $request->validated();

        $user = new User(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
        $user->role = UserRole::from($data['role']);
        $user->save();

        return (new UserResource($user))->response()->setStatusCode(201);
    }

    public function update(UpdateUserRequest $request, User $user): UserResource
    {
        $data = $request->validated();

        $user->fill(['name' => $data['name'], 'email' => $data['email']]);
        $user->role = UserRole::from($data['role']);
        $user->save();

        return new UserResource($user);
    }

    public function resetPassword(ResetUserPasswordRequest $request, User $user): Response
    {
        // Sanctum's AuthenticateSession rejects the user's sessions once the password hash changes.
        $user->update(['password' => $request->validated('password')]);

        return response()->noContent();
    }

    public function deactivate(Request $request, User $user): UserResource
    {
        $this->authorizeFor($request, 'deactivate', $user);

        if ($user->is($request->user())) {
            throw ValidationException::withMessages([
                'user' => 'You cannot deactivate your own account.',
            ]);
        }

        $user->forceFill(['deactivated_at' => now()])->save();

        // Belt and braces with EnsureUserIsActive: drop the stored sessions of the database driver.
        DB::table('sessions')->where('user_id', $user->id)->delete();

        return new UserResource($user);
    }

    public function reactivate(Request $request, User $user): UserResource
    {
        $this->authorizeFor($request, 'reactivate', $user);

        $user->forceFill(['deactivated_at' => null])->save();

        return new UserResource($user);
    }

    private function authorizeFor(Request $request, string $ability, User|string $target): void
    {
        abort_unless($request->user()->can($ability, $target), 403);
    }
}
