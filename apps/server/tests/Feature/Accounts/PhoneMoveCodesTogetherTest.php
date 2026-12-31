<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FlowsFixtures;

// Verifier round 2, N10 (plan-WP-07 decision 38: "both verified within one auth_tickets row"). The two codes of a
// phone move are checked TOGETHER and spent only when both are right. A wrong one counts against its own tries only;
// the right one beside it stays good. When a code can no longer pass (tries used up, expired) or the number turns out
// to be taken, the move is closed and the page offers the form again: no page is left open that can never succeed.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** The code row of a phone and purpose: [attempts, consumed]. */
function n10Code(string $phone, string $purpose): array
{
    $row = DB::table('otp_codes')->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))
        ->where('purpose', $purpose)->orderByDesc('created_at')->orderByDesc('id')->first();

    return [(int) $row->attempts, $row->consumed_at !== null];
}

function n10Wrong(string $right): string
{
    return $right === '000000' ? '111111' : '000000';
}

/**
 * A patient signed in on the app with a fresh step-up and an open move.
 *
 * @return array{user: User, auth: array<string, string>, old: string, new: string, id: string, ticket: string, oldCode: string, newCode: string}
 */
function n10ApiMove(?string $new = null): array
{
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    $new ??= FlowsFixtures::phone();
    [$token, $deviceId] = FlowsFixtures::appToken($user);
    $auth = ['Authorization' => "Bearer {$token}"];
    DB::table('device_sessions')->where('id', $deviceId)->update(['step_up_at' => test()->clock->now()]);
    app('auth')->forgetGuards();
    $started = test()->postJson('/api/v1/me/phone-change', ['phone' => $new], $auth)->assertCreated();

    return ['user' => $user, 'auth' => $auth, 'old' => $old, 'new' => $new, 'id' => (string) $started->json('request_id'),
        'ticket' => (string) $started->json('phone_change_ticket'),
        'oldCode' => AccountsFlowsFixtures::codeFor($old), 'newCode' => AccountsFlowsFixtures::codeFor($new)];
}

function n10ApiConfirm(array $move, string $oldCode, string $newCode)
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/me/phone-change/{$move['id']}/confirm",
        ['ticket' => $move['ticket'], 'old_code' => $oldCode, 'new_code' => $newCode], $move['auth']);
}

/**
 * A patient signed in on the web with a fresh step-up and an open move.
 *
 * @return array{user: User, old: string, new: string, id: string, oldCode: string, newCode: string}
 */
function n10WebMove(?string $new = null): array
{
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    $new ??= FlowsFixtures::phone();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    DB::table('device_sessions')->where('user_id', $user->id)->update(['step_up_at' => test()->clock->now()]);
    test()->post('/app/settings/phone', ['phone' => $new])->assertRedirect();

    return ['user' => $user, 'old' => $old, 'new' => $new, 'id' => (string) session('phone_change')['id'],
        'oldCode' => AccountsFlowsFixtures::codeFor($old), 'newCode' => AccountsFlowsFixtures::codeFor($new)];
}

/** The security page as the browser gets it: [phoneChange, problem, errors]. */
function n10Page(): array
{
    $props = json_decode((string) json_encode(test()->get('/app/settings/security')->assertOk()->viewData('page')['props']), true);

    return [$props['phoneChange'] ?? null, $props['problem'] ?? null, $props['errors'] ?? []];
}

it('a typo in one code leaves the other code good, and the next try with both right moves the number (API)', function (string $typoIn): void {
    $move = n10ApiMove();
    $oldTry = $typoIn === 'old' ? n10Wrong($move['oldCode']) : $move['oldCode'];
    $newTry = $typoIn === 'new' ? n10Wrong($move['newCode']) : $move['newCode'];

    $first = n10ApiConfirm($move, $oldTry, $newTry)->assertStatus(422)->assertJsonPath('code', 'code_invalid')->assertJsonPath('tries_left', 4);

    // Only the wrong code is named and counted; the right one is neither spent nor counted.
    expect(array_keys($first->json('errors')))->toBe([$typoIn.'_code'])
        ->and(n10Code($move['old'], 'phone_change_old'))->toBe([$typoIn === 'old' ? 1 : 0, false])
        ->and(n10Code($move['new'], 'phone_change_new'))->toBe([$typoIn === 'new' ? 1 : 0, false])
        ->and($move['user']->refresh()->phone_enc)->toBe($move['old']);

    n10ApiConfirm($move, $move['oldCode'], $move['newCode'])->assertNoContent();

    expect($move['user']->refresh()->phone_enc)->toBe($move['new'])
        ->and(n10Code($move['old'], 'phone_change_old')[1])->toBeTrue()
        ->and(n10Code($move['new'], 'phone_change_new')[1])->toBeTrue();
})->with(['old', 'new']);

it('two wrong codes are both named and each counts on its own row', function (): void {
    $move = n10ApiMove();

    $answer = n10ApiConfirm($move, n10Wrong($move['oldCode']), n10Wrong($move['newCode']))->assertStatus(422)->assertJsonPath('code', 'code_invalid');

    expect(array_keys($answer->json('errors')))->toEqualCanonicalizing(['old_code', 'new_code'])
        ->and(n10Code($move['old'], 'phone_change_old'))->toBe([1, false])
        ->and(n10Code($move['new'], 'phone_change_new'))->toBe([1, false]);
});

it('when a code has no tries left the move is closed with phone_change_expired, and a new move can start (API)', function (): void {
    $move = n10ApiMove();
    $wrong = n10Wrong($move['newCode']);

    for ($try = 1; $try <= 4; $try++) {
        n10ApiConfirm($move, $move['oldCode'], $wrong)->assertStatus(422)->assertJsonPath('code', 'code_invalid')->assertJsonPath('tries_left', 5 - $try);
    }
    // The fifth wrong try voids the new number's code: this move can never finish, and the answer says so.
    n10ApiConfirm($move, $move['oldCode'], $wrong)->assertStatus(422)->assertJsonPath('code', 'phone_change_expired');

    expect(DB::table('phone_change_requests')->where('id', $move['id'])->value('status'))->toBe('rejected')
        ->and($move['user']->refresh()->phone_enc)->toBe($move['old'])
        // The old number's code was right every time: never counted, never spent by a typo beside it.
        ->and(n10Code($move['old'], 'phone_change_old'))->toBe([0, false]);

    // The closed move's ticket is dead even with both right codes.
    expect(n10ApiConfirm($move, $move['oldCode'], $move['newCode'])->status())->toBeIn([409, 422])
        ->and($move['user']->refresh()->phone_enc)->toBe($move['old']);
});

it('a typo on the web keeps the page open with the field named, and both right codes then move the number', function (): void {
    $move = n10WebMove();

    $this->post("/app/settings/phone/{$move['id']}/confirm", ['old_code' => $move['oldCode'], 'new_code' => n10Wrong($move['newCode'])],
        ['X-Inertia' => 'true'])->assertStatus(303);

    [$open, $problem, $errors] = n10Page();
    expect($open)->not->toBeNull()
        ->and($open['actions']['confirm'])->toBe("/app/settings/phone/{$move['id']}/confirm")
        ->and($problem['code'] ?? null)->toBe('code_invalid')
        ->and($problem['triesLeft'] ?? null)->toBe(4)
        ->and(array_keys($errors))->toBe(['new_code'])
        ->and(n10Code($move['old'], 'phone_change_old'))->toBe([0, false]);

    $this->post("/app/settings/phone/{$move['id']}/confirm", ['old_code' => $move['oldCode'], 'new_code' => $move['newCode']],
        ['X-Inertia' => 'true'])->assertStatus(303);

    expect($move['user']->refresh()->phone_enc)->toBe($move['new'])
        ->and(n10Page()[0])->toBeNull();
});

it('the web page never stays open on a move that cannot finish: it goes back to the form with the reason', function (string $case): void {
    $taken = $case === 'number taken' ? (string) FlowsFixtures::patient()->phone_enc : null;
    $move = n10WebMove($taken);
    $post = fn (string $old, string $new) => $this->post("/app/settings/phone/{$move['id']}/confirm", ['old_code' => $old, 'new_code' => $new], ['X-Inertia' => 'true']);

    $expected = match ($case) {
        'tries used up' => (function () use ($move, $post): string {
            for ($try = 1; $try <= 5; $try++) {
                $post($move['oldCode'], n10Wrong($move['newCode']))->assertStatus(303);
            }

            return 'phone_change_expired';
        })(),
        'codes expired' => (function () use ($move, $post): string {
            $this->clock->advance('6 minutes');
            $post($move['oldCode'], $move['newCode'])->assertStatus(303);

            return 'phone_change_expired';
        })(),
        'ticket expired' => (function () use ($move, $post): string {
            DB::table('auth_tickets')->where('user_id', $move['user']->id)->where('kind', 'phone_change')
                ->update(['expires_at' => $this->clock->now()->subMinute()]);
            $post($move['oldCode'], $move['newCode'])->assertStatus(303);

            return 'ticket_invalid';
        })(),
        'number taken' => (function () use ($move, $post): string {
            $post($move['oldCode'], $move['newCode'])->assertStatus(303);

            return 'number_taken';
        })(),
    };

    [$open, $problem] = n10Page();
    expect($open)->toBeNull()
        ->and($problem['code'] ?? null)->toBe($expected)
        ->and(session('phone_change'))->toBeNull()
        ->and($move['user']->refresh()->phone_enc)->toBe($move['old'])
        ->and(DB::table('phone_change_requests')->where('id', $move['id'])->value('status'))->toBe('rejected');

    // The way forward: a new move starts from the same page.
    DB::table('device_sessions')->where('user_id', $move['user']->id)->update(['step_up_at' => $this->clock->now()]);
    $this->post('/app/settings/phone', ['phone' => FlowsFixtures::phone()])->assertRedirect();
    expect(session('phone_change')['id'] ?? null)->toBeString()->not->toBe($move['id']);
})->with(['tries used up', 'codes expired', 'ticket expired', 'number taken']);
