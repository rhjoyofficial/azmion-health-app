<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * files.encryption gets the word "pieces" (plan-WP-16 decision 28): recordings are sealed by us, 1 MB at a time, because our storage
 * locks nothing. It goes out one release before the first sealed file, so that a release taken back can still read all of them.
 *
 * down() is refused by the database as soon as one sealed file exists: the older code could never open it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE files
                DROP CONSTRAINT files_encryption_check,
                DROP CONSTRAINT files_wrapped_key_check,
                ADD CONSTRAINT files_encryption_check CHECK (encryption IN ('envelope','pieces','bucket','none')),
                ADD CONSTRAINT files_wrapped_key_check CHECK ((encryption IN ('envelope','pieces')) = (wrapped_data_key IS NOT NULL));
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE files
                DROP CONSTRAINT files_encryption_check,
                DROP CONSTRAINT files_wrapped_key_check,
                ADD CONSTRAINT files_encryption_check CHECK (encryption IN ('envelope','bucket','none')),
                ADD CONSTRAINT files_wrapped_key_check CHECK ((encryption = 'envelope') = (wrapped_data_key IS NOT NULL));
            SQL);
    }
};
