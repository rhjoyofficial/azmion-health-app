<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/*
 * Each hot "Q:" query of spec/02 for the WP-03 tables is served by the index built for it (plan-WP-03 proof).
 * The tables are near empty in a test, so the planner would rightly pick a sequential scan; `enable_seqscan = off`
 * (SET LOCAL: this test's transaction only) makes it show which index it CAN use. A missing or unusable index
 * shows up as the expected index name missing from the plan.
 */

const INDEX_USE_ID = '0194b3a0-0000-7000-8000-0000000000aa';

/** @return string The plan as text, one node per line. */
function indexUsePlan(string $sql, array $bindings = []): string
{
    DB::statement('SET LOCAL enable_seqscan = off');

    return collect(DB::select('EXPLAIN '.$sql, $bindings))->map(fn (object $row): string => $row->{'QUERY PLAN'})->implode("\n");
}

it('serves each hot query with its own index', function (string $sql, array $bindings, string|array $index): void {
    $plan = indexUsePlan($sql, $bindings);

    // Where spec/02 builds two indexes that both serve the query, either is right; which one the planner picks
    // depends on the table statistics left by earlier tests (verifier round 1: order-dependent failure).
    expect(collect((array) $index)->contains(fn (string $name): bool => str_contains($plan, $name)))
        ->toBeTrue("no expected index in the plan:\n{$plan}");
})->with([
    'latest OTP code to verify (FR-FND-05)' => [
        "SELECT * FROM otp_codes WHERE phone_hash = '\\x00'::bytea AND purpose = 'login' ORDER BY created_at DESC LIMIT 1",
        [], 'otp_codes_lookup_index',
    ],
    'roles of a user at login' => [
        'SELECT * FROM user_roles WHERE user_id = ? AND revoked_at IS NULL', [INDEX_USE_ID],
        ['user_roles_user_active_index', 'user_roles_active_unique'],
    ],
    'devices logged in' => [
        'SELECT * FROM device_sessions WHERE user_id = ? AND revoked_at IS NULL', [INDEX_USE_ID], 'device_sessions_user_active_index',
    ],
    'emergency access review queue' => [
        'SELECT * FROM emergency_accesses WHERE reviewed_at IS NULL ORDER BY opened_at LIMIT 50', [], 'emergency_accesses_review_queue_index',
    ],
    'current state of each consent' => [
        'SELECT * FROM consent_current WHERE person_id = ?', [INDEX_USE_ID], 'consent_records_current_index',
    ],
    'next open slot of a doctor (FR-BKG-01)' => [
        "SELECT * FROM slots WHERE doctor_id = ? AND status = 'open' AND starts_at > now() ORDER BY starts_at LIMIT 1",
        [INDEX_USE_ID], 'slots_open_index',
    ],
    'first free duty doctor (FR-BKG-03)' => [
        "SELECT * FROM duty_shift_members WHERE duty_shift_id = ? AND availability = 'available' ORDER BY last_assigned_at NULLS FIRST LIMIT 1 FOR UPDATE SKIP LOCKED",
        [INDEX_USE_ID], 'duty_shift_members_duty_shift_id_availability',
    ],
    'my bookings' => [
        'SELECT * FROM bookings WHERE person_id = ? ORDER BY scheduled_start DESC LIMIT 20', [INDEX_USE_ID], 'bookings_person_index',
    ],
    'doctor today queue (FR-DPT-01)' => [
        "SELECT * FROM bookings WHERE doctor_id = ? AND status IN ('confirmed','assigned','in_call')
            AND scheduled_start >= '2027-01-15 00:00+06' AND scheduled_start < '2027-01-16 00:00+06' ORDER BY scheduled_start",
        [INDEX_USE_ID], 'bookings_doctor_queue_index',
    ],
    'next patient in the instant queue (FR-BKG-03)' => [
        "SELECT * FROM queue_entries WHERE speciality_id = ? AND status = 'waiting' ORDER BY priority DESC, entered_at LIMIT 1",
        [INDEX_USE_ID], 'queue_entries_waiting_index',
    ],
]);
