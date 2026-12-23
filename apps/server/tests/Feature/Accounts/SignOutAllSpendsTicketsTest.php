<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\Support\PinHasher;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * "Sign out everywhere" by operations (plan-WP-08 decision 36, AD-09) also spends every open ticket of the account, as a
 * staff lock does (LockAccount::lockNow): somebody who passed the code step before it could otherwise still reset the PIN
 * or finish the sign-in, and hold a new session after operations signed the patient out. Through the real routes.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** The real button of AD-09, pressed by an operations user. */
function signOutAllPressed(User $patient): void
{
    AccessFixtures::signIn(AccessFixtures::staff(['OPS'], 'Ops One'));
    PeopleFixtures::form('post', "/admin/accounts/{$patient->id}/sign-out-all", ['reason' => 'The phone was stolen today'], '/admin/accounts')->assertStatus(303);
    expect(AccessFixtures::audits('account.signed_out_all'))->toHaveCount(1);
    app('auth')->forgetGuards();
    test()->flushSession();
}

/** A ticket won on the patient app with a code to the account's number. */
function signOutAllTicket(User $patient, ?string $purpose, string $nextStep): string
{
    $phone = (string) $patient->phone_enc;
    $asked = array_filter(['purpose' => $purpose]);
    test()->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'app' => 'patient'] + $asked)->assertStatus(202);

    return (string) test()->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => (string) FlowsFixtures::code($phone)] + $asked)
        ->assertOk()->assertJsonPath('next_step', $nextStep)->json('ticket');
}

it('refuses a forgot-PIN ticket won before the sign-out, and takes one won after it', function (): void {
    $patient = FlowsFixtures::patient();
    $before = signOutAllTicket($patient, 'pin_reset', 'pin_reset');

    signOutAllPressed($patient);

    $new = ['pin' => '739164', 'pin_confirmation' => '739164'];
    $this->postJson('/api/v1/auth/pin/reset', ['ticket' => $before] + $new)->assertStatus(409)->assertJsonPath('code', 'ticket_used');
    $patient->refresh();
    expect(app(PinHasher::class)->check($patient->id, FlowsFixtures::PIN, $patient->pin_hash))->toBeTrue()
        ->and(FactorsFixtures::events($patient, 'pin_reset'))->toBe([]);

    $this->clock->advance('2 minutes');
    $after = signOutAllTicket($patient, 'pin_reset', 'pin_reset');
    $this->postJson('/api/v1/auth/pin/reset', ['ticket' => $after] + $new)->assertSuccessful();
    $patient->refresh();
    expect(app(PinHasher::class)->check($patient->id, '739164', $patient->pin_hash))->toBeTrue();
});

it('refuses a sign-in ticket won before the sign-out, and takes one won after it', function (): void {
    $patient = FlowsFixtures::patient();
    $before = signOutAllTicket($patient, null, 'second_step');

    signOutAllPressed($patient);

    $this->postJson('/api/v1/auth/pin/verify', ['ticket' => $before, 'pin' => FlowsFixtures::PIN])->assertStatus(409)->assertJsonPath('code', 'ticket_used');
    expect(DB::table('personal_access_tokens')->where('tokenable_id', $patient->id)->count())->toBe(0)
        ->and(DB::table('device_sessions')->where('user_id', $patient->id)->whereNull('revoked_at')->count())->toBe(0);

    $this->clock->advance('2 minutes');
    $after = signOutAllTicket($patient, null, 'second_step');
    $this->postJson('/api/v1/auth/pin/verify', ['ticket' => $after, 'pin' => FlowsFixtures::PIN])->assertSuccessful();
    expect(DB::table('personal_access_tokens')->where('tokenable_id', $patient->id)->count())->toBe(1);
});

it('spends the codes sent before the sign-out, so whoever read one is not back in with it (review RW8D2, L-4)', function (?string $purpose): void {
    $patient = FlowsFixtures::patient();
    $other = FlowsFixtures::patient();
    $asked = array_filter(['purpose' => $purpose]);
    $codes = [];
    foreach ([$patient, $other] as $user) {
        $phone = (string) $user->phone_enc;
        $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'app' => 'patient'] + $asked)->assertStatus(202);
        $codes[] = ['phone' => $phone, 'code' => (string) FlowsFixtures::code($phone)] + $asked;
    }

    signOutAllPressed($patient);

    $this->postJson('/api/v1/auth/otp/verify', $codes[0])->assertStatus(422)->assertJsonPath('code', 'code_invalid')->assertJsonMissingPath('ticket');
    // The code of somebody else stands.
    $this->postJson('/api/v1/auth/otp/verify', $codes[1])->assertOk();
})->with(['sign in' => [null], 'forgot PIN' => ['pin_reset']]);

it('leaves the code of the staff login on the same number alone', function (): void {
    $patient = FlowsFixtures::patient();
    $id = OtpCode::factory()->create(['phone_hash' => $patient->phone_hash, 'purpose' => 'staff_sign_in', 'audience' => 'staff', 'expires_at' => $this->clock->now()->addMinutes(5)])->id;

    signOutAllPressed($patient);

    expect(OtpCode::query()->findOrFail($id)->consumed_at)->toBeNull();
});
