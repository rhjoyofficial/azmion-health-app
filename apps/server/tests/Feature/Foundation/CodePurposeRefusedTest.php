<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\FlowsFixtures;

// Verifier round 2, N11 (plan-WP-07 decision 6, RT-50): the public code request refuses, with 422 `purpose_not_allowed`,
// every purpose it may not be asked for: the server-only ones (`caregiver_invite`, `consent_proof`, `assist_session`),
// any unknown word, the phone move codes (asked only through the signed-in phone move routes), a staff sign-in on the
// patient app and a PIN reset on the doctor app (R1). Nothing is written and no SMS goes out.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** Rows a code request could have written: [codes, messages, events]. */
function n11Written(): array
{
    return [DB::table('otp_codes')->count(), DB::table('message_logs')->count(), DB::table('auth_events')->count()];
}

it('refuses a purpose that may not be asked for on the code request, and writes nothing', function (string $app, string $purpose): void {
    // An account that could sign in on that app, so a code WOULD be written if the purpose were let through.
    $phone = (string) FlowsFixtures::login([$app === 'doctor' ? 'DOC' : 'PAT'])->phone_enc;

    $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'app' => $app, 'purpose' => $purpose])
        ->assertStatus(422)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'purpose_not_allowed');

    expect(n11Written())->toBe([0, 0, 0]);
})->with([
    'caregiver_invite (WP-08, server only)' => ['patient', 'caregiver_invite'],
    'consent_proof (WP-12, server only)' => ['patient', 'consent_proof'],
    'assist_session (WP-12, server only)' => ['patient', 'assist_session'],
    'an unknown word' => ['patient', 'banana'],
    'upper case is not the purpose' => ['patient', 'SIGN_IN'],
    'phone_change_old without the phone move' => ['patient', 'phone_change_old'],
    'phone_change_new without the phone move' => ['patient', 'phone_change_new'],
    'staff_sign_in on the patient app' => ['patient', 'staff_sign_in'],
    'caregiver_invite on the doctor app' => ['doctor', 'caregiver_invite'],
    'an unknown word on the doctor app' => ['doctor', 'banana'],
    'pin_reset on the doctor app (R1)' => ['doctor', 'pin_reset'],
]);

it('still sends the code for the purposes a request may ask for', function (string $app, ?string $purpose, string $stored): void {
    $phone = (string) FlowsFixtures::login([$app === 'doctor' ? 'DOC' : 'PAT'])->phone_enc;

    $this->postJson('/api/v1/auth/otp/request', array_filter(['phone' => $phone, 'app' => $app, 'purpose' => $purpose], fn ($v) => $v !== null))
        ->assertStatus(202);

    expect(DB::table('otp_codes')->pluck('purpose')->all())->toBe([$stored])
        ->and(FlowsFixtures::code($phone))->not->toBeNull();
})->with([
    'patient app, no purpose' => ['patient', null, 'sign_in'],
    'patient app, sign_in' => ['patient', 'sign_in', 'sign_in'],
    'patient app, sign_up' => ['patient', 'sign_up', 'sign_in'],
    'patient app, new_device' => ['patient', 'new_device', 'sign_in'],
    'patient app, pin_reset' => ['patient', 'pin_reset', 'pin_reset'],
    'doctor app, no purpose' => ['doctor', null, 'staff_sign_in'],
    'doctor app, sign_in' => ['doctor', 'sign_in', 'staff_sign_in'],
    'doctor app, staff_sign_in' => ['doctor', 'staff_sign_in', 'staff_sign_in'],
]);
