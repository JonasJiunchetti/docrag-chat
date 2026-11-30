<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Dev-only accounts with a well-known password. Safe to run repeatedly.
 */
class UserSeeder extends Seeder
{
    private const PASSWORD = 'password';

    /**
     * @var list<array{name: string, email: string, role: UserRole}>
     */
    private const USERS = [
        ['name' => 'Jonas', 'email' => 'jonas@teste.com', 'role' => UserRole::Admin],
        ['name' => 'Employee', 'email' => 'employee@teste.com', 'role' => UserRole::Employee],
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('UserSeeder creates accounts with a known password and must not run in production.');
        }

        foreach (self::USERS as $account) {
            $user = User::firstOrNew(['email' => $account['email']]);

            // `role` is not mass assignable, so it is set explicitly.
            $user->name = $account['name'];
            $user->password = self::PASSWORD;
            $user->role = $account['role'];
            $user->email_verified_at ??= now();
            $user->deactivated_at = null;
            $user->save();
        }
    }
}
