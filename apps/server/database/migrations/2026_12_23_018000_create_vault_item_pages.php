<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * WP-18a, the vault (plan-WP-18 "Database first", decisions 7, 9, 16 and 19).
 * - vault_item_pages: one stored picture of an upload. vault_items.file_id holds one file and a paper report has 2 to 10
 *   pages; file_id keeps pointing at page 1, so a reader that expects one file sees the same shape as before.
 * - A session is a 24-hour scratch row and must be deletable while its item lives: SET NULL. The CHECK then makes whoever
 *   deletes an unconfirmed session delete its pages first, so no page row is left that belongs to nothing.
 * - 50 is the hard ceiling of the schema; the business value is the setting vault.item_max_pages.
 * - page_count: how many pages were announced. Without it a report whose last page is missing passes as complete.
 * - original_file_id: the kept original PDF (CR-30), first of the session, then of the item.
 * - zz_row_version on vault_items: Edit and Delete compare the version of the page the person saw (App\Core\Http\ETag).
 * - purged_at: title and bytes of a deleted upload are gone for good, so the purge never reads a finished item again.
 */
return new class extends Migration
{
    public function up(): void
    {
        // page_count and from_pdf have no default: nothing wrote this table before WP-18, and a value cannot be guessed.
        $sessions = DB::table('upload_sessions')->count();
        if ($sessions > 0) {
            throw new RuntimeException("018000: upload_sessions holds {$sessions} row(s) whose page count nobody knows. "
                .'They are unfinished uploads (24 hours): delete them, then migrate again.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE vault_item_pages (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                upload_session_id uuid NULL,
                vault_item_id uuid NULL,
                page_no smallint NOT NULL,
                file_id uuid NOT NULL,
                width_px integer NOT NULL,
                height_px integer NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT vault_item_pages_upload_session_id_foreign FOREIGN KEY (upload_session_id)
                    REFERENCES upload_sessions (id) ON DELETE SET NULL,
                CONSTRAINT vault_item_pages_vault_item_id_foreign FOREIGN KEY (vault_item_id)
                    REFERENCES vault_items (id) ON DELETE RESTRICT,
                CONSTRAINT vault_item_pages_file_id_foreign FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE RESTRICT,
                -- A page sent again after a lost answer is the same row.
                CONSTRAINT vault_item_pages_upload_session_id_page_no_unique UNIQUE (upload_session_id, page_no),
                -- Q: which item does this file belong to, when it is served.
                CONSTRAINT vault_item_pages_file_id_unique UNIQUE (file_id),
                CONSTRAINT vault_item_pages_parent_check CHECK (upload_session_id IS NOT NULL OR vault_item_id IS NOT NULL),
                CONSTRAINT vault_item_pages_page_no_check CHECK (page_no BETWEEN 1 AND 50),
                CONSTRAINT vault_item_pages_width_px_check CHECK (width_px > 0),
                CONSTRAINT vault_item_pages_height_px_check CHECK (height_px > 0)
            );
            -- One page n per item, also after its session is gone. Q: the pages of an item in order; page counts of a list.
            CREATE UNIQUE INDEX vault_item_pages_item_index ON vault_item_pages (vault_item_id, page_no)
                WHERE vault_item_id IS NOT NULL;

            ALTER TABLE upload_sessions
                ADD COLUMN page_count smallint NOT NULL,
                ADD COLUMN from_pdf boolean NOT NULL,
                ADD COLUMN original_file_id uuid NULL,
                ADD CONSTRAINT upload_sessions_page_count_check CHECK (page_count BETWEEN 1 AND 50),
                ADD CONSTRAINT upload_sessions_original_file_check CHECK (original_file_id IS NULL OR from_pdf),
                ADD CONSTRAINT upload_sessions_original_file_id_foreign FOREIGN KEY (original_file_id)
                    REFERENCES files (id) ON DELETE RESTRICT,
                ADD CONSTRAINT upload_sessions_original_file_id_unique UNIQUE (original_file_id);

            ALTER TABLE vault_items
                ADD COLUMN original_file_id uuid NULL,
                ADD COLUMN purged_at timestamptz(6) NULL,
                ADD CONSTRAINT vault_items_purged_check CHECK (purged_at IS NULL OR status = 'deleted'),
                ADD CONSTRAINT vault_items_original_file_id_foreign FOREIGN KEY (original_file_id)
                    REFERENCES files (id) ON DELETE RESTRICT,
                ADD CONSTRAINT vault_items_original_file_id_unique UNIQUE (original_file_id);
            -- Q: deleted uploads whose files still live, oldest first; it empties as the purge works.
            CREATE INDEX vault_items_purge_index ON vault_items (deleted_at)
                WHERE status = 'deleted' AND source = 'upload' AND purged_at IS NULL;
            SQL);
        RowVersion::guard('vault_items');
    }

    public function down(): void
    {
        // Going down would throw away pages 2 and up of people's reports, and their original PDFs.
        $kept = DB::table('vault_item_pages')->whereNotNull('vault_item_id')->exists()
            || DB::table('vault_items')->whereNotNull('original_file_id')->exists();
        if ($kept) {
            throw new RuntimeException('018000: vault items have pages or an original PDF, which this rollback would lose. '
                .'On a database in use switch the uploads off instead (plan-WP-18, Rollback); on a developer PC run '
                .'migrate:fresh.');
        }

        RowVersion::unguard('vault_items');
        DB::unprepared(<<<'SQL'
            DROP INDEX vault_items_purge_index;
            ALTER TABLE vault_items DROP COLUMN purged_at, DROP COLUMN original_file_id;
            ALTER TABLE upload_sessions DROP COLUMN original_file_id, DROP COLUMN from_pdf, DROP COLUMN page_count;
            DROP TABLE vault_item_pages;
            SQL);
    }
};
