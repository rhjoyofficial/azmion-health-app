<?php

declare(strict_types=1);

use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\RacePair;

/*
 * What a race commits goes with down(), also the grants of a role: they have no id of their own, and one that stays behind without its
 * permission breaks every later test of the same database that copies a role.
 */

it('takes the grants away with the permissions they name', function (): void {
    $pair = new RacePair;
    $pair->committed(fn () => (new PermissionCatalogueSeeder)->run());
    expect($pair->on(fn (): int => DB::table('role_permissions')->count()))->toBeGreaterThan(100);

    $pair->down();

    expect(DB::table('role_permissions')->whereNotIn('permission_id', DB::table('permissions')->select('id'))
        ->orWhereNotIn('role_id', DB::table('roles')->select('id'))->count())->toBe(0);
});
