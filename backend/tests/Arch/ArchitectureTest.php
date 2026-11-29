<?php

/*
 * Architecture rules. Only repositories talk to the database, controllers handle HTTP only,
 * services know nothing about HTTP. "Dependencies come through constructors only" cannot be
 * expressed with arch(); the custom PHPStan rule in phpstan/Rules covers it.
 */

arch('controllers do not use the DB facade or query builders')
    ->expect('App\Http\Controllers')
    ->not->toUse([
        'Illuminate\Support\Facades\DB',
        'Illuminate\Database\Query\Builder',
        'Illuminate\Database\Eloquent\Builder',
    ]);

arch('services do not depend on Illuminate\Http')
    ->expect('App\Services')
    ->not->toUse('Illuminate\Http');

arch('only repositories use the DB facade or query builders')
    ->expect('App')
    ->not->toUse([
        'Illuminate\Support\Facades\DB',
        'Illuminate\Database\Query\Builder',
        'Illuminate\Database\Eloquent\Builder',
    ])
    ->ignoring('App\Repositories');

arch('no debugging helpers are left in the code')
    ->expect(['dd', 'dump', 'ray', 'var_dump'])
    ->not->toBeUsed();

/* php preset: no debug functions, no eval/exit, strict equality helpers etc. */
arch()->preset()->php();
