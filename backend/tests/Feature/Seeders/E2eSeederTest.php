<?php

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\E2eSeeder;

it('refuses to run against any database but docrag_e2e and creates nothing', function (string $database) {
    config(['database.connections.pgsql.database' => $database]);

    expect(fn () => (new E2eSeeder)->run())->toThrow(RuntimeException::class, 'only runs against the "docrag_e2e" database');

    expect(User::count())->toBe(0);
})->with(['docrag', 'docrag_test']);

it('creates an active admin and an active employee on docrag_e2e', function () {
    // The connection is already open on docrag_test inside the test transaction, so only the name the guard reads
    // changes; the rows land in the rolled-back test database.
    config(['database.connections.pgsql.database' => 'docrag_e2e']);

    (new E2eSeeder)->run();

    $admin = User::firstWhere('email', 'e2e-admin@example.test');
    $employee = User::firstWhere('email', 'e2e-employee@example.test');

    expect($admin->role)->toBe(UserRole::Admin)->and($admin->isActive())->toBeTrue()
        ->and($employee->role)->toBe(UserRole::Employee)->and($employee->isActive())->toBeTrue();

    $this->postJson('/api/login', ['email' => 'e2e-employee@example.test', 'password' => 'e2e-employee-password'])
        ->assertOk()
        ->assertJsonPath('data.role', 'employee');
});

it('can run twice without duplicating accounts', function () {
    config(['database.connections.pgsql.database' => 'docrag_e2e']);

    (new E2eSeeder)->run();
    (new E2eSeeder)->run();

    expect(User::count())->toBe(2);
});
