<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The admin role's grants change only on the seed path (plan-WP-09 decision 29, `role_permissions_adm_guard`). A test
 * that must plant a state the guard never allows (a missing ADM grant the seeder puts back, an empty catalogue that
 * db:seed fills again, a key the database does not hold yet) switches the guard off for its own writes only. The
 * ALTER TABLE runs inside the test's transaction, so RefreshDatabase undoes it even if the test fails.
 */
final class AdminGrants
{
    /**
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public static function unguarded(Closure $write): mixed
    {
        return SmallAccount::aside(function () use ($write): mixed {
            DB::statement('ALTER TABLE role_permissions DISABLE TRIGGER role_permissions_adm_guard');
            try {
                return $write();
            } finally {
                DB::statement('ALTER TABLE role_permissions ENABLE TRIGGER role_permissions_adm_guard');
            }
        });
    }
}
