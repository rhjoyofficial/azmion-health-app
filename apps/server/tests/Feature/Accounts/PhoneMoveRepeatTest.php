<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FlowsFixtures;

// Verifier round 3, R3-L3 and R3-M1 (plan-WP-07 decision 38, departure B-R3M1): a confirm that arrives again after the
// move finished (a double tap, a retry after a lost answer) gets a truthful answer. The same right codes get the
// answer of the first confirm and write nothing more; anything else is told the step was already completed. It is
// never told "these codes no longer work, start again" when the number did move. The race itself is in
// tests/Feature/Schema/Concurrency/PhoneMoveRaceTest.php.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

function r3RepeatWrong(string $right): string
{
    return $right === '000000' ? '111111' : '000000';
}

/**
 * A patient on the app with a fresh step-up and a move that has just finished with both right codes.
 *
 * @return array{user: User, auth: array<string, string>, old: string, new: string, id: string, ticket: string, oldCode: string, newCode: string}
 */
function r3RepeatFinishedApiMove(): array
{
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    [$token, $deviceId] = FlowsFixtures::appToken($user);
    $auth = ['Authorization' => "Bearer {$token}"];
    DB::table('device_sessions')->where('id', $deviceId)->update(['step_up_at' => test()->clock->now()]);
    app('auth')->forgetGuards();
    $started = test()->postJson('/api/v1/me/phone-change', ['phone' => $new], $auth)->assertCreated();
    $move = ['user' => $user, 'auth' => $auth, 'old' => $old, 'new' => $new, 'id' => (string) $started->json('request_id'),
        'ticket' => (string) $started->json('phone_change_ticket'),
        'oldCode' => AccountsFlowsFixtures::codeFor($old), 'newCode' => AccountsFlowsFixtures::codeFor($new)];
    r3RepeatApiConfirm($move, $move['oldCode'], $move['newCode'])->assertNoContent();

    return $move;
}

function r3RepeatApiConfirm(array $move, string $oldCode, string $newCode)
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/me/phone-change/{$move['id']}/confirm",
        ['ticket' => $move['ticket'], 'old_code' => $oldCode, 'new_code' => $newCode], $move['auth']);
}

/** What a finished move has written, to compare before and after a second arrival. */
function r3RepeatWritten(array $move): array
{
    $user = $move['user']->id;

    return [
        'phone' => $move['user']->refresh()->phone_enc,
        'request' => DB::table('phone_change_requests')->where('id', $move['id'])->value('status'),
        'phoneChangedEvents' => DB::table('auth_events')->where('user_id', $user)->where('event', 'phone_changed')->count(),
        'freezeTickets' => DB::table('auth_tickets')->where('user_id', $user)->where('kind', 'freeze')->count(),
        'messages' => DB::table('message_logs')->count(),
        'notices' => DB::table('notifications')->where('user_id', $user)->count(),
        'audits' => DB::table('audit_logs')->count(),
        'wrongTries' => (int) DB::table('otp_codes')->sum('attempts'),
    ];
}

it('the same right confirm sent again after the move finished gets the same answer, and nothing more is written (API)', function (): void {
    $move = r3RepeatFinishedApiMove();
    $before = r3RepeatWritten($move);
    expect($before['phone'])->toBe($move['new'])->and($before['request'])->toBe('completed')
        ->and($before['phoneChangedEvents'])->toBe(1)->and($before['freezeTickets'])->toBe(1);

    r3RepeatApiConfirm($move, $move['oldCode'], $move['newCode'])->assertNoContent();
    r3RepeatApiConfirm($move, $move['oldCode'], $move['newCode'])->assertNoContent();

    expect(r3RepeatWritten($move))->toBe($before);
});

it('a second confirm of a finished move with a wrong code is told the step was already completed, never success and never "start again" (API)', function (string $typoIn): void {
    $move = r3RepeatFinishedApiMove();
    $before = r3RepeatWritten($move);

    r3RepeatApiConfirm($move, $typoIn === 'old' ? r3RepeatWrong($move['oldCode']) : $move['oldCode'],
        $typoIn === 'new' ? r3RepeatWrong($move['newCode']) : $move['newCode'])
        ->assertStatus(409)->assertJsonPath('code', 'ticket_used');

    expect(r3RepeatWritten($move))->toBe($before);
})->with(['old', 'new']);

it('a second post of the web confirm after the move finished gets the first answer with the same codes, and "already completed" with a wrong one', function (): void {
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    DB::table('device_sessions')->where('user_id', $user->id)->update(['step_up_at' => $this->clock->now()]);
    $this->post('/app/settings/phone', ['phone' => $new])->assertRedirect();
    $id = (string) session('phone_change')['id'];
    $codes = ['old_code' => AccountsFlowsFixtures::codeFor($old), 'new_code' => AccountsFlowsFixtures::codeFor($new)];
    $this->post("/app/settings/phone/{$id}/confirm", $codes, ['X-Inertia' => 'true'])->assertStatus(303);
    expect($user->refresh()->phone_enc)->toBe($new)->and(session('phone_change'))->toBeNull();

    $page = fn (): array => json_decode((string) json_encode($this->get('/app/settings/security')->assertOk()->viewData('page')['props']), true);
    $written = fn (): array => [DB::table('audit_logs')->count(), DB::table('message_logs')->count(), (int) DB::table('otp_codes')->sum('attempts'),
        DB::table('auth_events')->where('user_id', $user->id)->where('event', 'phone_changed')->count()];
    $before = $written();

    // The second arrival: the session no longer holds the move, the request it names is this account's finished one.
    // With the codes the move was finished with it is answered like the first: back to the page, no problem on it.
    $this->post("/app/settings/phone/{$id}/confirm", $codes, ['X-Inertia' => 'true'])->assertStatus(303);
    $props = $page();
    expect($props['problem'] ?? null)->toBeNull()
        ->and($props['phoneChange'] ?? null)->toBeNull();

    // With a wrong code it is told the step was already completed, not that its ticket is invalid.
    $this->post("/app/settings/phone/{$id}/confirm", ['old_code' => $codes['old_code'], 'new_code' => r3RepeatWrong($codes['new_code'])],
        ['X-Inertia' => 'true'])->assertStatus(303);
    $props = $page();
    expect($props['problem']['code'] ?? null)->toBe('ticket_used')
        ->and($props['phoneChange'] ?? null)->toBeNull()
        ->and($written())->toBe($before)
        ->and($user->refresh()->phone_enc)->toBe($new)
        ->and(DB::table('phone_change_requests')->where('id', $id)->value('status'))->toBe('completed');
});

it('the finished move of ANOTHER account is never named: its id on the web confirm answers ticket_invalid', function (): void {
    $move = r3RepeatFinishedApiMove();
    $other = FlowsFixtures::patient();
    app('auth')->forgetGuards();
    FlowsFixtures::webSignIn($other, 'app')->assertRedirect('/app');

    $this->postJson("/app/settings/phone/{$move['id']}/confirm", ['old_code' => $move['oldCode'], 'new_code' => $move['newCode']])
        ->assertStatus(422)->assertJsonPath('code', 'ticket_invalid');

    expect(User::query()->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $move['new'])))->value('id'))->toBe($move['user']->id);
});
