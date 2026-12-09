<?php

declare(strict_types=1);

use App\Core\Health\HealthCheck;

/*
 * Layer and hygiene rules (NFR-11). More rules join as modules arrive (WP-02 onward):
 * a module may use another module only through its public Actions or Events.
 */

arch('no debugging calls are left in the code')
    ->expect(['dd', 'dump', 'ddd', 'ray', 'var_dump', 'print_r', 'die', 'exit'])
    ->not->toBeUsed();

arch('env() is read only inside config files')
    ->expect('env')
    ->not->toBeUsedIn('App');

arch('shared building blocks never depend on feature modules')
    ->expect('App\Core')
    ->not->toUse('App\Modules');

arch('our own code uses strict types')
    ->expect('App\Core')
    ->toUseStrictTypes();

arch('every health check follows the contract and cannot be extended')
    ->expect('App\Core\Health\Checks')
    ->toImplement(HealthCheck::class)
    ->toBeFinal();

arch('controllers stay thin: no direct database queries')
    ->expect('App\Http\Controllers')
    ->not->toUse('Illuminate\Support\Facades\DB');

arch()->preset()->security();
