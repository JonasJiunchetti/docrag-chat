<?php

namespace App\Providers\Fixtures;

use App\Services\UserService;

class InjectionOutsideCheckedNamespaces
{
    public function boot(UserService $users): void {}
}
