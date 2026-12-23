<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The small copies of a picture are found by the start of their keys (cms-variants/{id}/, video-cover-variants/{id}/). The
 * unique index on (bucket, object_key) sorts by the rules of a language and cannot answer that, so every page with a
 * picture read all public files. This one sorts by bytes.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('CREATE INDEX files_live_key_index ON files (bucket, object_key COLLATE "C") WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        DB::unprepared('DROP INDEX files_live_key_index');
    }
};
