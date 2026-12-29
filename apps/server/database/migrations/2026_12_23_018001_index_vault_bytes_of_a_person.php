<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * WP-18a, review of the uploads, finding 2: how much the vault of one person holds is added up each time an upload is opened.
 * The size stands in the index, so the sum never reads the rows; a deleted file leaves the index.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Q: the bytes of the living vault files of one person (OpenUpload).
            CREATE INDEX files_vault_owner_size_index ON files (owner_person_id) INCLUDE (size_bytes)
                WHERE bucket = 'vault' AND deleted_at IS NULL;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP INDEX files_vault_owner_size_index;');
    }
};
