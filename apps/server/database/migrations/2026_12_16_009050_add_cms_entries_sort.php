<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The order of CMS entries on the website (plan-WP-09 decision 42a, handed over by plan-WP-10): service, faq and
 * legal entries are listed by `sort`, then slug; page and post ignore it. Instant on PostgreSQL 18 (a constant
 * default writes no rows).
 *
 * The row version of cms_entries is held by the database, whole row (decisions 42a and 53, lead decision of
 * 18 Dec 2026): every real write of an entry row (publish, schedule, unpublish, the legal-draft flag, the fold of a
 * due schedule) makes an open order field stale. A saved draft does not: it inserts a version row only.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE cms_entries ADD COLUMN sort integer NOT NULL DEFAULT 0, ADD CONSTRAINT cms_entries_sort_check CHECK (sort BETWEEN 0 AND 9999)');

        RowVersion::guard('cms_entries');
    }

    public function down(): void
    {
        RowVersion::unguard('cms_entries');

        DB::statement('ALTER TABLE cms_entries DROP CONSTRAINT IF EXISTS cms_entries_sort_check, DROP COLUMN IF EXISTS sort');
    }
};
