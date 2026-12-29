<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-08 decision 48 as corrected on 25 Dec 2026: a consent text may say that it also opens the form and the recording of a
 * consult (`consult_form`). Which purposes a text has is asked at the caregiver link that was agreed to on it, so an agreement made
 * before never grows. Nothing else changes: a published text stays frozen, and a new version may still never drop a purpose.
 */
return new class extends Migration
{
    private const string BEFORE = "'terms','privacy','recording','ai_listening','improvement','offers','consult','sharing'";

    public function up(): void
    {
        $this->allow(self::BEFORE.",'consult_form'");
    }

    public function down(): void
    {
        // PostgreSQL checks the rows that are there: with a text that has the purpose this stops, and the evidence stays as it is.
        $this->allow(self::BEFORE);
    }

    /** @param  literal-string  $purposes */
    private function allow(string $purposes): void
    {
        DB::unprepared("ALTER TABLE consent_documents DROP CONSTRAINT consent_documents_purposes_check,
            ADD CONSTRAINT consent_documents_purposes_check CHECK (cardinality(purposes) > 0 AND purposes <@ ARRAY[{$purposes}]::text[])");
        DB::unprepared("ALTER TABLE consent_records DROP CONSTRAINT consent_records_purpose_check,
            ADD CONSTRAINT consent_records_purpose_check CHECK (purpose IN ({$purposes}))");
    }
};
