<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * The two accounts the Playwright journeys log in with (specs/features/011). The credentials are fixed and
 * public on purpose, so this seeder refuses to run against any database but the throwaway e2e one.
 * Neither account has to change its password. The same values live in e2e/support/accounts.ts.
 */
class E2eSeeder extends Seeder
{
    public const DATABASE = 'docrag_e2e';

    /**
     * @var list<array{name: string, email: string, password: string, role: UserRole}>
     */
    private const ACCOUNTS = [
        ['name' => 'E2E Admin', 'email' => 'e2e-admin@example.test', 'password' => 'e2e-admin-password', 'role' => UserRole::Admin],
        ['name' => 'E2E Employee', 'email' => 'e2e-employee@example.test', 'password' => 'e2e-employee-password', 'role' => UserRole::Employee],
    ];

    public function run(): void
    {
        $default = config('database.default');
        $database = is_string($default) ? config("database.connections.{$default}.database") : null;

        if ($database !== self::DATABASE) {
            $shown = is_string($database) ? $database : 'unknown';

            throw new RuntimeException('E2eSeeder creates accounts with known passwords and only runs against the "'.self::DATABASE.'" database, not "'.$shown.'".');
        }

        foreach (self::ACCOUNTS as $account) {
            $user = User::firstOrNew(['email' => $account['email']]);

            // `role` is not mass assignable, so it is set explicitly.
            $user->name = $account['name'];
            $user->password = $account['password'];
            $user->role = $account['role'];
            $user->email_verified_at ??= now();
            $user->deactivated_at = null;
            $user->save();
        }
    }
}
