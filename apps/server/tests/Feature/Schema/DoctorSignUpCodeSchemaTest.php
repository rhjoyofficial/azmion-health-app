<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Migration 2026_12_22_011090 (plan-WP-11 decision 5): otp_codes takes the purpose doctor_sign_up, the twelfth value.
 */

const WP11_PURPOSES_BEFORE = ['sign_up', 'sign_in', 'staff_sign_in', 'new_device', 'pin_reset', 'phone_change_old', 'phone_change_new',
    'caregiver_invite', 'consent_proof', 'assist_session', 'phone_move_new'];

/** @return list<string> */
function wp11PurposeValues(): array
{
    $definition = (string) DB::selectOne("SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = 'otp_codes_purpose_check'")->def;
    preg_match_all("/'([a-z_]+)'::text/", $definition, $matches);

    return $matches[1];
}

function wp11PurposeRow(string $purpose): bool
{
    return DB::insert("INSERT INTO otp_codes (phone_hash, purpose, code_hash, expires_at, audience)
        VALUES (decode(?, 'hex'), ?, 'x', TIMESTAMPTZ '2027-01-15 06:00:00+00', 'doctor')", [bin2hex(random_bytes(32)), $purpose]);
}

it('takes the thirteen purposes and no other', function (): void {
    expect(wp11PurposeValues())->toBe([...WP11_PURPOSES_BEFORE, 'doctor_sign_up', 'alarm_phone']) // the last: plan-WP-15, 015020
        ->and(wp11PurposeRow('doctor_sign_up'))->toBeTrue()
        ->and(fn () => DB::transaction(fn () => wp11PurposeRow('doctor_signup')))->toThrow(QueryException::class, 'otp_codes_purpose_check');
});

it('goes back to the eleven, also with such codes in the table, and forward again', function (): void {
    wp11PurposeRow('doctor_sign_up');
    wp11PurposeRow('sign_in');
    $migration = require database_path('migrations/2026_12_22_011090_add_doctor_sign_up_code_purpose.php');

    $migration->down();
    expect(wp11PurposeValues())->toBe(WP11_PURPOSES_BEFORE)
        ->and(DB::table('otp_codes')->pluck('purpose')->all())->toBe(['sign_in']);

    $migration->up();
    expect(wp11PurposeValues())->toHaveCount(12)->and(wp11PurposeRow('doctor_sign_up'))->toBeTrue();
});
