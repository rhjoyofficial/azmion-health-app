<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;

/*
 * The row version of a consent text cannot be forgotten (plan-WP-08 decisions 8 and 25, review of group C, M4): the page
 * of a pair of drafts sends back the version it showed, and a save or a publish from an old page is refused. The trigger
 * `zz_row_version` runs after consent_documents_freeze_published and consent_documents_version_guard (by name), so a
 * published text stays frozen. See App\Core\Database\RowVersion.
 */
return new class extends Migration
{
    public function up(): void
    {
        RowVersion::guard('consent_documents');
    }

    public function down(): void
    {
        RowVersion::unguard('consent_documents');
    }
};
