<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\OtpHasher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FlowsFixtures;

// Verifier round 4 (plan-WP-07 decision 38), the LOW findings of the phone move that one request at a time shows:
// - R4-L2: on the web, a late copy of an OLDER finished confirm never drops the move that is open in the session;
// - R4-L3: a confirm whose account a staff lock locked after the request passed sign-in moves nothing;
// - R4-L7: the repeat rule of a finished move (VerifyCode::sameAsSpent) compares only SPENT codes, so it can never
//   become an uncounted test of a live code.
// The races of round 4 are in tests/Feature/Schema/Concurrency/PhoneMoveNeighbourRaceTest.php.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/**
 * A patient on the app with a fresh step-up and a move started (not confirmed).
 *
 * @return array{user: User, auth: array<string, string>, old: string, new: string, id: string, ticket: string, oldCode: string, newCode: string}
 */
function r4MoveStartedOnApi(): array
{
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    [$token, $deviceId] = FlowsFixtures::appToken($user);
    $auth = ['Authorization' => "Bearer {$token}"];
    DB::table('device_sessions')->where('id', $deviceId)->update(['step_up_at' => test()->clock->now()]);
    app('auth')->forgetGuards();
    $started = test()->postJson('/api/v1/me/phone-change', ['phone' => $new], $auth)->assertCreated();

    return ['user' => $user, 'auth' => $auth, 'old' => $old, 'new' => $new, 'id' => (string) $started->json('request_id'),
        'ticket' => (string) $started->json('phone_change_ticket'),
        'oldCode' => AccountsFlowsFixtures::codeFor($old), 'newCode' => AccountsFlowsFixtures::codeFor($new)];
}

function r4ApiConfirm(array $move, string $oldCode, string $newCode)
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/me/phone-change/{$move['id']}/confirm",
        ['ticket' => $move['ticket'], 'old_code' => $oldCode, 'new_code' => $newCode], $move['auth']);
}

it('web: a late copy of an older finished confirm keeps the move that is open in the session (R4-L2)', function (): void {
    $user = FlowsFixtures::patient();
    $first = (string) $user->phone_enc;
    $second = FlowsFixtures::phone();
    $third = FlowsFixtures::phone();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    DB::table('device_sessions')->where('user_id', $user->id)->update(['step_up_at' => $this->clock->now()]);
    $page = fn (): array => json_decode((string) json_encode($this->get('/app/settings/security')->assertOk()->viewData('page')['props']), true);

    // Move 1 finishes.
    $this->post('/app/settings/phone', ['phone' => $second])->assertRedirect();
    $move1 = (string) session('phone_change')['id'];
    $codes1 = ['old_code' => AccountsFlowsFixtures::codeFor($first), 'new_code' => AccountsFlowsFixtures::codeFor($second)];
    $this->post("/app/settings/phone/{$move1}/confirm", $codes1, ['X-Inertia' => 'true'])->assertStatus(303);
    expect($user->refresh()->phone_enc)->toBe($second);

    // Move 2 starts and is open on the page.
    $this->clock->advance('PT1S');
    $this->post('/app/settings/phone', ['phone' => $third])->assertRedirect();
    $move2 = (string) session('phone_change')['id'];
    $codes2 = ['old_code' => AccountsFlowsFixtures::codeFor($second), 'new_code' => AccountsFlowsFixtures::codeFor($third)];

    // A late copy of move 1's confirm arrives in the same browser. It is answered as before (its own move did finish
    // with these codes), but the open move 2 stays open: before round 4 the session let go of it first.
    $this->post("/app/settings/phone/{$move1}/confirm", $codes1, ['X-Inertia' => 'true'])->assertStatus(303);
    $props = $page();
    expect($props['problem'] ?? null)->toBeNull()
        ->and((string) ($props['phoneChange']['actions']['confirm'] ?? 'no open move'))->toEndWith("/settings/phone/{$move2}/confirm")
        ->and(DB::table('phone_change_requests')->where('id', $move2)->value('status'))->toBe('pending');

    // And move 2 still finishes with its own codes.
    $this->post("/app/settings/phone/{$move2}/confirm", $codes2, ['X-Inertia' => 'true'])->assertStatus(303);
    expect($page()['problem'] ?? null)->toBeNull()
        ->and($user->refresh()->phone_enc)->toBe($third)
        ->and(DB::table('phone_change_requests')->where('id', $move2)->value('status'))->toBe('completed');
});

it('a confirm whose account was locked after the request passed sign-in moves nothing and spends nothing (R4-L3)', function (): void {
    $move = r4MoveStartedOnApi();
    $user = $move['user'];
    // The staff lock commits between the sign-in check of the confirm request and its transaction: the model the
    // request carries still says active.
    DB::table('users')->where('id', $user->id)->update(['status' => 'locked']);
    expect($user->status)->toBe('active');

    $refused = null;
    try {
        app(ConfirmPhoneChange::class)->handle($user, Surface::PatientApp, $move['ticket'], $move['id'], $move['oldCode'], $move['newCode'], null);
    } catch (AuthProblem $problem) {
        $refused = $problem;
    }

    expect($refused?->problem)->toBe('account_locked')
        ->and($refused?->status)->toBe(423)
        ->and(User::query()->findOrFail($user->id)->phone_enc)->toBe($move['old'])
        ->and(DB::table('phone_change_requests')->where('id', $move['id'])->value('status'))->toBe('pending')
        ->and(DB::table('auth_tickets')->where('user_id', $user->id)->where('kind', 'phone_change')->whereNotNull('consumed_at')->count())->toBe(0)
        ->and(DB::table('otp_codes')->whereNotNull('consumed_at')->whereIn('purpose', ['phone_change_old', 'phone_change_new'])->count())->toBe(0)
        ->and((int) DB::table('otp_codes')->sum('attempts'))->toBe(0)
        ->and(DB::table('auth_events')->where('user_id', $user->id)->where('event', 'phone_changed')->count())->toBe(0);
});

it('the repeat of a finished move never compares a LIVE code: a live code of the old number gets ticket_used and no try (R4-L7)', function (): void {
    $move = r4MoveStartedOnApi();
    r4ApiConfirm($move, $move['oldCode'], $move['newCode'])->assertNoContent();

    // A live code of the old number, newer than the spent one (as when the number came back to this account and a
    // new move from it is open). Typed into a replay of the finished move it must not be judged at all.
    $this->clock->advance('PT1S');
    $now = $this->clock->now();
    $id = (string) Str::uuid7();
    $live = '246813';
    OtpCode::query()->create(['id' => $id, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $move['old']), 'purpose' => 'phone_change_old',
        'audience' => Surface::PatientApp->audience(), 'code_hash' => app(OtpHasher::class)->hash($id, $live), 'attempts' => 0,
        'expires_at' => $now->addMinutes(5), 'created_at' => $now, 'updated_at' => $now]);

    r4ApiConfirm($move, $live, $move['newCode'])->assertStatus(409)->assertJsonPath('code', 'ticket_used');
    r4ApiConfirm($move, $live === '000000' ? '111111' : '000000', $move['newCode'])->assertStatus(409)->assertJsonPath('code', 'ticket_used');

    expect(DB::table('otp_codes')->where('id', $id)->value('attempts'))->toBe(0)
        ->and(DB::table('otp_codes')->where('id', $id)->value('consumed_at'))->toBeNull();
});
