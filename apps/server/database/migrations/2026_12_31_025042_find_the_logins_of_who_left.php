<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-25 decision 12: every night asks which logins of staff and partners left long ago. They are a handful among the accounts of
 * all patients, and the index on the roles held only those that are open.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared("CREATE INDEX users_workers_index ON users (created_at) WHERE account_kind IN ('staff', 'partner') AND status <> 'erased'");
        DB::unprepared('CREATE INDEX user_roles_user_id_index ON user_roles (user_id, revoked_at)');
    }

    public function down(): void
    {
        DB::unprepared('DROP INDEX user_roles_user_id_index');
        DB::unprepared('DROP INDEX users_workers_index');
    }
};
