<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
 * The reads of the form and the recording by their index (plan-WP-12, "Every real query and its index"). The tables are near empty in a
 * test, so the planner is told not to read them from end to end.
 */

it('finds the form, the recording and the earlier words by an index', function (string $sql, string $index): void {
    DB::statement('SET LOCAL enable_seqscan = off');
    $plan = collect(DB::select("EXPLAIN {$sql}"))->pluck('QUERY PLAN')->implode("\n");

    expect($plan)->toContain($index);
})->with([
    'the form of a booking' => ["SELECT * FROM intake_forms WHERE booking_id = '0194b3a0-0000-7000-8000-0000000000aa'", 'intake_forms_booking_id_unique'],
    'the recording of a booking' => ["SELECT * FROM voice_notes WHERE booking_id = '0194b3a0-0000-7000-8000-0000000000aa'", 'voice_notes_booking_id_unique'],
    'the recording behind a signed link' => ["SELECT * FROM voice_notes WHERE file_id = '0194b3a0-0000-7000-8000-0000000000aa'", 'voice_notes_file_id_index'],
    'what this login wrote before' => ["SELECT * FROM intake_forms WHERE submitted_by = '0194b3a0-0000-7000-8000-0000000000aa' ORDER BY submitted_at DESC LIMIT 1", 'intake_forms_submitted_by_index'],
]);
