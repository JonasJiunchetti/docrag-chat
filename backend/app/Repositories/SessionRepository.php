<?php

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

/**
 * The only place that touches the `sessions` table of the database session driver.
 */
class SessionRepository
{
    public function deleteForUser(int $userId): void
    {
        DB::table('sessions')->where('user_id', $userId)->delete();
    }
}
