<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Models\User;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

// plan-WP-07 decision 38, R12, R13: moving an account to a new number (codes to both, step-up, every device out).

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** Start a move for the user to a fresh number; returns [new phone, the started move]. */
function phoneChangeStart(User $user): array
{
    $new = FlowsFixtures::phone();
    $started = app(StartPhoneChange::class)->handle($user, Surface::PatientApp, $new, 'bn');

    return [$new, $started];
}

it('moves the number with both codes: new phone stored, other devices out, event, audit, notice and the not-me SMS (decision 38)', function (): void {
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    [$keepToken, $keepId] = FlowsFixtures::appToken($user);
    [, $otherId] = FlowsFixtures::appToken($user);
    [$new, $started] = phoneChangeStart($user);

    app(ConfirmPhoneChange::class)->handle($user, Surface::PatientApp, $started['ticket'], $started['requestId'],
        AccountsFlowsFixtures::codeFor($old), AccountsFlowsFixtures::codeFor($new), $keepId);

    $user->refresh();
    expect($user->phone_enc)->toBe($new)
        ->and(DB::table('phone_change_requests')->where('id', $started['requestId'])->value('status'))->toBe('completed')
        ->and(FlowsFixtures::tokens($otherId))->toBe(0)
        ->and(FlowsFixtures::tokens($keepId))->toBe(1)
        ->and(FactorsFixtures::events($user, 'phone_changed'))->toHaveCount(1)
        ->and(DB::table('notifications')->where('user_id', $user->id)->where('template_key', 'security.phone_changed')->count())->toBe(1)
        ->and(AccountsFlowsFixtures::freezeToken($old))->toBeString()
        ->and($started['oldMasked'])->not->toContain(substr($old, 6, 4));
    expect($keepToken)->toBeString();
});

it('a wrong code on either number changes nothing and counts the failure (R5)', function (string $which): void {
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    [$new, $started] = phoneChangeStart($user);
    $oldCode = AccountsFlowsFixtures::codeFor($old);
    $newCode = AccountsFlowsFixtures::codeFor($new);
    $wrong = fn (string $right): string => $right === '000000' ? '111111' : '000000';

    $refused = null;
    try {
        app(ConfirmPhoneChange::class)->handle($user, Surface::PatientApp, $started['ticket'], $started['requestId'],
            $which === 'old' ? $wrong($oldCode) : $oldCode, $which === 'new' ? $wrong($newCode) : $newCode, null);
    } catch (CodeProblem $problem) {
        $refused = $problem->problemCode;
    }

    expect($refused)->toBe('code_invalid')
        ->and($user->refresh()->phone_enc)->toBe($old)
        ->and(DB::table('phone_change_requests')->where('id', $started['requestId'])->value('status'))->toBe('pending')
        ->and(DB::table('otp_codes')->where('attempts', '>', 0)->count())->toBe(1);
})->with(['old', 'new']);

it('a number another patient holds answers number_taken only after both codes are right (R13)', function (): void {
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    $other = FlowsFixtures::patient();
    $taken = (string) $other->phone_enc;
    $started = app(StartPhoneChange::class)->handle($user, Surface::PatientApp, $taken, 'bn');

    $problem = FactorsFixtures::problem(fn () => app(ConfirmPhoneChange::class)->handle($user, Surface::PatientApp, $started['ticket'],
        $started['requestId'], AccountsFlowsFixtures::codeFor($old), AccountsFlowsFixtures::codeFor($taken), null));

    expect($problem?->problem)->toBe('number_taken')
        ->and($user->refresh()->phone_enc)->toBe($old);
});

it('the same number is refused, and a new start rejects the older open move', function (): void {
    $user = FlowsFixtures::patient();
    [, $first] = phoneChangeStart($user);

    expect(fn () => app(StartPhoneChange::class)->handle($user, Surface::PatientApp, (string) $user->phone_enc, 'bn'))
        ->toThrow(CodeProblem::class);
    phoneChangeStart($user);

    expect(DB::table('phone_change_requests')->where('id', $first['requestId'])->value('status'))->toBe('rejected');
});

it('the API move needs a fresh step-up and answers masked numbers only; confirm switches the number (R12)', function (): void {
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    [$token, $deviceId] = FlowsFixtures::appToken($user);
    $auth = ['Authorization' => "Bearer {$token}"];
    $new = FlowsFixtures::phone();

    $this->postJson('/api/v1/me/phone-change', ['phone' => $new], $auth)->assertForbidden()->assertJsonPath('code', 'step_up_required');

    DB::table('device_sessions')->where('id', $deviceId)->update(['step_up_at' => $this->clock->now()]);
    app('auth')->forgetGuards();
    $started = $this->postJson('/api/v1/me/phone-change', ['phone' => $new], $auth)->assertCreated();
    expect(json_encode($started->json()))->not->toContain(substr($new, 4))->not->toContain(substr($old, 4));

    app('auth')->forgetGuards();
    $this->postJson("/api/v1/me/phone-change/{$started->json('request_id')}/confirm", [
        'ticket' => $started->json('phone_change_ticket'), 'old_code' => AccountsFlowsFixtures::codeFor($old), 'new_code' => AccountsFlowsFixtures::codeFor($new),
    ], $auth)->assertNoContent();

    expect($user->refresh()->phone_enc)->toBe($new)
        ->and(User::query()->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $old)))->exists())->toBeFalse();
});

it('the web move keeps its ticket in the session, and the confirm URL of another move is refused', function (): void {
    $user = FlowsFixtures::patient();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    DB::table('device_sessions')->where('user_id', $user->id)->update(['step_up_at' => $this->clock->now()]);
    $new = FlowsFixtures::phone();

    $this->post('/app/settings/phone', ['phone' => $new])->assertRedirect();
    $open = session('phone_change');
    expect($open['id'] ?? null)->toBeString();

    $this->postJson('/app/settings/phone/01900000-0000-7000-8000-000000000000/confirm', ['old_code' => '123456', 'new_code' => '123456'])
        ->assertStatus(422)->assertJsonPath('code', 'ticket_invalid');
    expect($user->refresh()->phone_enc)->not->toBe($new);
});
