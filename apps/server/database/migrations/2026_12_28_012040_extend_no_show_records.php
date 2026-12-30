<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M04 no-show (plan-WP-12 decision 42): the office may overrule the rule. Who did it, when and why stand together or not at all, and the
 * record itself stays: what the rule found is never written over.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('no_show_records', function (Blueprint $table): void {
            $table->timestampTz('overridden_at', 6)->nullable();
            $table->foreignUuid('overridden_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->text('override_reason')->nullable();
            // Q: how often a doctor did not come in the last 30 days.
            $table->index(['party', 'detected_at']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE no_show_records
                ADD CONSTRAINT no_show_records_override_check CHECK (num_nonnulls(overridden_at, overridden_by, override_reason) IN (0, 3)),
                ADD CONSTRAINT no_show_records_override_reason_check CHECK (char_length(override_reason) BETWEEN 10 AND 500);
            SQL);
    }

    public function down(): void
    {
        // The CHECKs go with the columns.
        DB::unprepared(<<<'SQL'
            DROP INDEX no_show_records_party_detected_at_index;
            ALTER TABLE no_show_records
                DROP COLUMN overridden_at,
                DROP COLUMN overridden_by,
                DROP COLUMN override_reason;
            SQL);
    }
};
