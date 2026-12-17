<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The row version of `areas` cannot be forgotten (shared base of WP-08 and WP-09, piece 6; independent
 * verification, finding C-1). App\Core\Http\ETag makes a row's version from its updated_at; RowVersion::guard()
 * puts the trigger `zz_row_version` on the table, which moves updated_at forward on every UPDATE that changes the
 * row and did not move it itself. See App\Core\Database\RowVersion.
 *
 * The base guards `areas` only: it is the table the base's own stale-save tests run on, and it is written rarely.
 * Every other table whose rows carry a version is guarded by the work package that uses it, in its own migration:
 * `persons` (WP-08), `roles`, `staff_profiles` and `cms_entries` (WP-09). tests/Feature/Schema/RowVersionTest.php
 * fails the gate for a table that is named in an ETag call and has no trigger.
 */
return new class extends Migration
{
    public function up(): void
    {
        RowVersion::guard('areas');
    }

    public function down(): void
    {
        RowVersion::unguard('areas');
        // No CASCADE: while another table still carries the trigger, this fails instead of taking its guard away.
        DB::unprepared('DROP FUNCTION IF EXISTS '.RowVersion::FUNCTION.'()');
    }
};
