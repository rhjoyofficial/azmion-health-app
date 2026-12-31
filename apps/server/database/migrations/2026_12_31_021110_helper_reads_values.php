<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The helper reads a value of an own report back (FR-AIP-03, plan-WP-21 point 18): a line may point at the value, and there is one more reason
 * to say no. No foreign key: the line keeps neutral words, so a value that is gone leaves nothing behind that could not be shown.
 */
return new class extends Migration
{
    private const string SOURCES = "'helper_topic','medicine_explanation','speciality'";

    private const string REASONS = "'switch_off','dose_change','diagnosis_request','out_of_scope','not_own_medicine','better_doctor','no_approved_text','unsafe_reply'";

    public function up(): void
    {
        $this->allow(self::SOURCES.",'observation'", self::REASONS.",'not_own_value'");
    }

    public function down(): void
    {
        if (DB::table('ai_chat_messages')->where('source_type', 'observation')->orWhere('refusal_reason', 'not_own_value')->exists()) {
            throw new RuntimeException('2026_12_31_021110 does not go back: talks point at values.');
        }
        $this->allow(self::SOURCES, self::REASONS);
    }

    /**
     * @param  literal-string  $sources
     * @param  literal-string  $reasons
     */
    private function allow(string $sources, string $reasons): void
    {
        DB::unprepared(<<<SQL
            ALTER TABLE ai_chat_messages
                DROP CONSTRAINT ai_chat_messages_source_type_check,
                ADD CONSTRAINT ai_chat_messages_source_type_check CHECK (source_type IN ({$sources})),
                DROP CONSTRAINT ai_chat_messages_refusal_reason_check,
                ADD CONSTRAINT ai_chat_messages_refusal_reason_check CHECK (refusal_reason IN ({$reasons}));
            SQL);
    }
};
