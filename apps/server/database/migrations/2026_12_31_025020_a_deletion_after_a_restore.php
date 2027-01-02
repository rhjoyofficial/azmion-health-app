<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-25 decision 14: origin `restore` of a data rights request. Somebody was erased, the database came back from a copy in which something of
 * theirs is still open, and they wait switched off for the second erasure. Nobody asked for it and nobody can keep it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared("ALTER TABLE data_rights_requests DROP CONSTRAINT data_rights_requests_origin_check,
            ADD CONSTRAINT data_rights_requests_origin_check CHECK (origin IN ('request','consent_withdrawal','operations','restore'))");
    }

    /** Stops while such a request is there: with another origin somebody could keep a record that was deleted. */
    public function down(): void
    {
        if (DB::table('data_rights_requests')->where('origin', 'restore')->exists()) {
            throw new RuntimeException('025020: there are deletions after a restore, and the rule before this migration knows none.');
        }
        DB::unprepared("ALTER TABLE data_rights_requests DROP CONSTRAINT data_rights_requests_origin_check,
            ADD CONSTRAINT data_rights_requests_origin_check CHECK (origin IN ('request','consent_withdrawal','operations'))");
    }
};
