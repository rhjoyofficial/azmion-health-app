<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The size of a website picture in whole pixels, as it is stored (WP-10): a page keeps the place of a picture while it
 * loads. Only an original under cms/images/ has one; every other object, and a picture nobody measured yet, has NULL in
 * both. `cms:image-variants` measures the pictures that were stored before. down() loses nothing that command cannot
 * read again from the stored pictures.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE files
                ADD COLUMN width_px integer,
                ADD COLUMN height_px integer,
                -- Both NULL or both above 0. One NULL alone makes the first part false, so the whole is never unknown for it.
                ADD CONSTRAINT files_picture_size_check
                    CHECK ((width_px IS NULL) = (height_px IS NULL) AND width_px > 0 AND height_px > 0);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE files
                DROP CONSTRAINT files_picture_size_check,
                DROP COLUMN height_px,
                DROP COLUMN width_px;
            SQL);
    }
};
