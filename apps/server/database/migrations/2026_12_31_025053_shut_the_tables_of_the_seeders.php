<?php

declare(strict_types=1);

use App\Core\Database\RuntimeAccount;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Hardening of the database, 4 of 4. The account of the app gets no write right on the tables that only seeders and migrations change
 * (App\Core\Database\RuntimeAccount has the list), and the right to call writers_now().
 *
 * One guard writes into such a table: role_permissions_health_guard holds the row of the permission with an UPDATE that changes nothing
 * (2026_12_16_009020), when the office gives a right to a role that may see no health data. It does that with the rights of the owner now.
 * Nobody can call it or hang it on a table of their own.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('ALTER FUNCTION role_permissions_health_guard() SECURITY DEFINER;
            REVOKE ALL ON FUNCTION role_permissions_health_guard() FROM PUBLIC;');
        RuntimeAccount::settle();
    }

    public function down(): void
    {
        RuntimeAccount::unsettle();
        DB::unprepared('ALTER FUNCTION role_permissions_health_guard() SECURITY INVOKER;
            GRANT EXECUTE ON FUNCTION role_permissions_health_guard() TO PUBLIC;');
    }
};
