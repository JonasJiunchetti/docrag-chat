<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

function newUserPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Grace Hopper',
        'email' => 'grace@example.com',
        'role' => 'employee',
        'password' => 'temporary-password-1',
    ], $overrides);
}

function editPayload(User $user, array $overrides = []): array
{
    return array_merge(['name' => $user->name, 'email' => $user->email, 'role' => $user->role->value], $overrides);
}

function loginAs(User $user, string $password = 'password')
{
    return test()->postJson('/api/login', ['email' => $user->email, 'password' => $password]);
}

// Access matrix: guest 401, employee 403, admin allowed.

dataset('endpoints', [
    'list' => ['getJson', fn () => '/api/users', []],
    'create' => ['postJson', fn () => '/api/users', newUserPayload()],
    'update' => ['patchJson', fn (User $t) => "/api/users/{$t->id}", ['name' => 'X', 'email' => 'x@example.com', 'role' => 'employee']],
    'reset' => ['postJson', fn (User $t) => "/api/users/{$t->id}/reset-password", ['password' => 'another-long-password']],
    'deactivate' => ['postJson', fn (User $t) => "/api/users/{$t->id}/deactivate", []],
    'reactivate' => ['postJson', fn (User $t) => "/api/users/{$t->id}/reactivate", []],
]);

it('answers 401 to guests', function (string $method, Closure $url, array $payload) {
    $target = User::factory()->create();

    $this->{$method}($url($target), $payload)->assertUnauthorized();
})->with('endpoints');

it('answers 403 to employees and changes nothing', function (string $method, Closure $url, array $payload) {
    $target = User::factory()->create();
    $this->actingAs(User::factory()->create());

    $this->{$method}($url($target), $payload)->assertForbidden();

    expect(User::count())->toBe(2)
        ->and($target->fresh()->only('name', 'email'))->toBe($target->only('name', 'email'))
        ->and($target->fresh()->deactivated_at)->toBeNull();
})->with('endpoints');

// Listing

it('lists all users with role and state', function () {
    $this->actingAs($admin = User::factory()->admin()->create(['name' => 'Ada']));
    $gone = User::factory()->deactivated()->create(['name' => 'Bob']);

    $this->getJson('/api/users')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $admin->id)
        ->assertJsonPath('data.0.role', 'admin')
        ->assertJsonPath('data.1.id', $gone->id)
        ->assertJsonPath('data.1.deactivated_at', fn ($v) => $v !== null)
        ->assertJsonMissingPath('data.0.password');
});

// Create

it('creates an active user who can log in with the temporary password', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->postJson('/api/users', newUserPayload(['email' => '  Grace@Example.COM ']))
        ->assertCreated()
        ->assertJsonPath('data.email', 'grace@example.com')
        ->assertJsonPath('data.role', 'employee')
        ->assertJsonPath('data.deactivated_at', null);

    $this->app['auth']->forgetGuards();
    $this->flushSession();
    loginAs(User::where('email', 'grace@example.com')->first(), 'temporary-password-1')->assertOk();
});

it('rejects invalid creation input without creating anything', function (array $overrides, string $field) {
    $this->actingAs(User::factory()->admin()->create(['email' => 'taken@example.com']));

    $this->postJson('/api/users', newUserPayload($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(User::count())->toBe(1);
})->with([
    'duplicate email' => [['email' => 'taken@example.com'], 'email'],
    'duplicate email other case' => [['email' => 'TAKEN@example.com'], 'email'],
    'short password' => [['password' => 'short'], 'password'],
    'invalid role' => [['role' => 'owner'], 'role'],
    'missing name' => [['name' => ''], 'name'],
]);

// Update

it('edits another user', function () {
    $this->actingAs(User::factory()->admin()->create());
    $target = User::factory()->create();

    $this->patchJson("/api/users/{$target->id}", ['name' => 'New Name', 'email' => 'New@Example.com', 'role' => 'admin'])
        ->assertOk()
        ->assertJsonPath('data.name', 'New Name')
        ->assertJsonPath('data.email', 'new@example.com')
        ->assertJsonPath('data.role', 'admin');

    $this->getJson('/api/users')->assertJsonFragment(['email' => 'new@example.com', 'role' => 'admin']);
});

it('rejects invalid edits without changing anything', function (array $overrides, string $field) {
    $this->actingAs(User::factory()->admin()->create(['email' => 'taken@example.com']));
    $target = User::factory()->create(['name' => 'Before']);

    $this->patchJson("/api/users/{$target->id}", editPayload($target, $overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect($target->fresh()->only('name', 'email', 'role'))->toEqual($target->only('name', 'email', 'role'));
})->with([
    'duplicate email' => [['email' => 'Taken@example.com'], 'email'],
    'invalid role' => [['role' => 'owner'], 'role'],
]);

it('lets an admin save their own record without changing the role', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    $this->patchJson("/api/users/{$admin->id}", editPayload($admin, ['name' => 'Renamed']))
        ->assertOk()
        ->assertJsonPath('data.name', 'Renamed');
});

it('refuses to let an admin change their own role', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    $this->patchJson("/api/users/{$admin->id}", editPayload($admin, ['name' => 'Renamed', 'role' => 'employee']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('role');

    expect($admin->fresh()->role->value)->toBe('admin')->and($admin->fresh()->name)->toBe($admin->name);
});

// Reset password

it('resets a password and ends the user\'s sessions', function () {
    $target = User::factory()->create();
    $session = loginAs($target)->assertOk();
    $this->withSessionFrom($session)->getJson('/api/me')->assertOk();

    $this->app['auth']->forgetGuards();
    $this->flushSession();
    $this->actingAs(User::factory()->admin()->create());
    $this->postJson("/api/users/{$target->id}/reset-password", ['password' => 'brand-new-password-1'])
        ->assertNoContent();

    $this->app['auth']->forgetGuards();
    $this->withSessionFrom($session)->getJson('/api/me')->assertUnauthorized();

    $this->app['auth']->forgetGuards();
    $this->flushSession();
    loginAs($target, 'password')->assertUnprocessable();
    loginAs($target, 'brand-new-password-1')->assertOk();
});

it('rejects a short reset password', function () {
    $this->actingAs(User::factory()->admin()->create());
    $target = User::factory()->create();

    $this->postJson("/api/users/{$target->id}/reset-password", ['password' => 'short'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('password');

    expect(Hash::check('password', $target->fresh()->password))->toBeTrue();
});

// Deactivate / reactivate

it('deactivates a user: no login, no session, stored sessions dropped', function () {
    $target = User::factory()->create();
    $session = loginAs($target)->assertOk();
    DB::table('sessions')->insert([
        'id' => 'stored', 'user_id' => $target->id, 'payload' => '', 'last_activity' => time(),
    ]);

    $this->app['auth']->forgetGuards();
    $this->flushSession();
    $this->actingAs(User::factory()->admin()->create());
    $this->postJson("/api/users/{$target->id}/deactivate")
        ->assertOk()
        ->assertJsonPath('data.deactivated_at', fn ($v) => $v !== null);

    expect(DB::table('sessions')->where('user_id', $target->id)->count())->toBe(0);

    $this->app['auth']->forgetGuards();
    $this->withSessionFrom($session)->getJson('/api/me')->assertUnauthorized();

    $this->app['auth']->forgetGuards();
    $this->flushSession();
    loginAs($target)
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', trans('auth.failed'));
});

it('reactivates a user who can then log in again', function () {
    $target = User::factory()->deactivated()->create();
    $this->actingAs(User::factory()->admin()->create());

    $this->postJson("/api/users/{$target->id}/reactivate")
        ->assertOk()
        ->assertJsonPath('data.deactivated_at', null);

    $this->app['auth']->forgetGuards();
    $this->flushSession();
    loginAs($target)->assertOk();
});

it('refuses to let an admin deactivate themselves', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    $this->postJson("/api/users/{$admin->id}/deactivate")->assertUnprocessable();

    expect($admin->fresh()->deactivated_at)->toBeNull();
});

it('returns 404 for an unknown user', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->postJson('/api/users/9999/deactivate')->assertNotFound();
});
