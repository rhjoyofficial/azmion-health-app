<?php

declare(strict_types=1);

use App\Core\Ids\SystemActor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The system user (plan-WP-03 decision 7): rows written by jobs and seeders point at a real users row, so author
 * columns can carry foreign keys. A migration, not a seeder: it must exist wherever the schema exists (tests run
 * migrations, not seeders). Locked staff account, no phone, no PIN, no password, no roles: it can never sign in.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->insert([
            'id' => SystemActor::ID,
            'account_kind' => 'staff',
            'email' => SystemActor::EMAIL,
            'name' => 'System',
            'status' => 'locked',
            'two_factor_required' => true,
            'locale' => 'en',
        ]);
    }

    public function down(): void
    {
        DB::table('users')->where('id', SystemActor::ID)->delete();
    }
};
