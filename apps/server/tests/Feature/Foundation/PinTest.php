<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Foundation\Actions\ChangePin;
use App\Modules\Foundation\Actions\SetPin;
use App\Modules\Foundation\Actions\VerifyPin;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\PinHasher;
use Illuminate\Support\Facades\DB;
use Tests\Support\FactorsFixtures;

/*
 * PIN set, check and change (plan-WP-07 decisions 10, 11, 12, 23; R5, R7, R26). The lock itself: PinLockTest.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    FactorsFixtures::boot();
});

it('sets the first PIN of a doctor without one: hashed over the user id, a PIN second step row, audited', function (): void {
    $user = FactorsFixtures::user(['DOC'], pin: null);
    UserTwoFactor::query()->where('user_id', $user->id)->delete();

    app(SetPin::class)->handle($user, FactorsFixtures::PIN, FactorsFixtures::PIN);

    $user->refresh();
    $twoFactor = UserTwoFactor::query()->where('user_id', $user->id)->sole();
    expect(app(PinHasher::class)->check($user->id, FactorsFixtures::PIN, $user->pin_hash))->toBeTrue()
        ->and($user->pin_changed_at?->toIso8601ZuluString())->toBe('2027-01-15T06:00:00Z')
        ->and($twoFactor->method)->toBe('pin')
        ->and($twoFactor->enabled)->toBeTrue()
        ->and(FactorsFixtures::audits($user->id))->toContain('pin.set')
        ->and(DB::table('audit_logs')->where('action', 'pin.set')->value('after'))->not->toContain(FactorsFixtures::PIN);
});

it('uses up an open enrolment window when the PIN is set (R7: single use)', function (): void {
    $admin = FactorsFixtures::user(['ADM']);
    $user = FactorsFixtures::user(['OPS'], pin: null);
    UserTwoFactor::query()->where('user_id', $user->id)->update(['enrol_until' => '2027-01-16 06:00:00+00', 'enrol_opened_by' => $admin->id]);

    app(SetPin::class)->handle($user, FactorsFixtures::PIN, FactorsFixtures::PIN);

    $twoFactor = UserTwoFactor::query()->where('user_id', $user->id)->sole();
    expect($twoFactor->enrol_until)->toBeNull()->and($twoFactor->enrol_opened_by)->toBeNull();
});

it('refuses two PINs that differ, a PIN that is not 6 digits and an easy PIN, before anything is written', function (string $pin, string $again, string $code): void {
    $user = FactorsFixtures::user(['DOC'], pin: null);

    $problem = FactorsFixtures::problem(fn () => app(SetPin::class)->handle($user, $pin, $again));

    expect($problem?->problem)->toBe($code)
        ->and($problem?->status)->toBe(422)
        ->and($user->refresh()->pin_hash)->toBeNull();
})->with([
    'mismatch' => ['482916', '482917', 'pin_mismatch'],
    'five digits' => ['48291', '48291', 'pin_format'],
    'letters' => ['48a916', '48a916', 'pin_format'],
    'repeated' => ['111111', '111111', 'pin_too_easy'],
    'run' => ['345678', '345678', 'pin_too_easy'],
    'common' => ['520520', '520520', 'pin_too_easy'],
]);

it('never overwrites an existing PIN (that is ChangePin or ResetPin)', function (): void {
    $user = FactorsFixtures::user(['PAT']);

    expect(fn () => app(SetPin::class)->handle($user, FactorsFixtures::OTHER_PIN, FactorsFixtures::OTHER_PIN))
        ->toThrow(LogicException::class);
    expect(app(PinHasher::class)->check($user->id, FactorsFixtures::PIN, $user->refresh()->pin_hash))->toBeTrue();
});

it('accepts the right PIN and writes pin_ok', function (): void {
    $user = FactorsFixtures::user(['PAT']);

    app(VerifyPin::class)->handle($user, FactorsFixtures::PIN);

    expect(FactorsFixtures::events($user))->toBe(['pin_ok']);
});

it('refuses a wrong PIN with 422 pin_invalid, and the pin_failed row is committed before the error (R5)', function (): void {
    $user = FactorsFixtures::user(['PAT']);
    $level = DB::transactionLevel();

    $problem = FactorsFixtures::problem(fn () => app(VerifyPin::class)->handle($user, FactorsFixtures::OTHER_PIN));

    // The Action's transaction ended before the error: the row is there, at the caller's level, not rolled back.
    expect($problem?->problem)->toBe('pin_invalid')
        ->and($problem?->status)->toBe(422)
        ->and(DB::transactionLevel())->toBe($level)
        ->and(FactorsFixtures::events($user))->toBe(['pin_failed']);
});

it('refuses a user without a PIN like a wrong PIN', function (): void {
    $user = FactorsFixtures::user(['DOC'], pin: null);

    expect(FactorsFixtures::problem(fn () => app(VerifyPin::class)->handle($user, FactorsFixtures::PIN))?->problem)->toBe('pin_invalid');
});

it('stores the event with the /24 network and the current device session, never the PIN', function (): void {
    $user = FactorsFixtures::user(['PAT']);
    $device = FactorsFixtures::device($user);

    FactorsFixtures::problem(fn () => app(VerifyPin::class)->handle($user, FactorsFixtures::OTHER_PIN));

    $row = DB::table('auth_events')->where('user_id', $user->id)->sole();
    expect($row->device_session_id)->toBe($device->id)
        ->and($row->ip)->toBe('127.0.0.0/24')
        ->and($row->factor)->toBe('pin')
        ->and(json_encode($row))->not->toContain(FactorsFixtures::OTHER_PIN);
});

it('changes the PIN with the old PIN and the new one twice: hash, time, audit', function (): void {
    $user = FactorsFixtures::user(['PAT']);
    $this->clock->advance('1 hour');

    app(ChangePin::class)->handle($user, FactorsFixtures::PIN, FactorsFixtures::OTHER_PIN, FactorsFixtures::OTHER_PIN);

    $user->refresh();
    expect(app(PinHasher::class)->check($user->id, FactorsFixtures::OTHER_PIN, $user->pin_hash))->toBeTrue()
        ->and(app(PinHasher::class)->check($user->id, FactorsFixtures::PIN, $user->pin_hash))->toBeFalse()
        ->and($user->pin_changed_at?->toIso8601ZuluString())->toBe('2027-01-15T07:00:00Z')
        ->and(FactorsFixtures::audits($user->id))->toContain('pin.changed');
});

it('checks the new PIN before the old one, so a typo in the new PIN costs no try', function (): void {
    $user = FactorsFixtures::user(['PAT']);

    $problem = FactorsFixtures::problem(fn () => app(ChangePin::class)->handle($user, '000999', FactorsFixtures::OTHER_PIN, '730159'));

    expect($problem?->problem)->toBe('pin_mismatch')->and(FactorsFixtures::events($user))->toBe([]);
});

it('refuses a wrong old PIN under the lock and keeps the PIN', function (): void {
    $user = FactorsFixtures::user(['PAT']);

    $problem = FactorsFixtures::problem(fn () => app(ChangePin::class)->handle($user, '000999', FactorsFixtures::OTHER_PIN, FactorsFixtures::OTHER_PIN));

    expect($problem?->problem)->toBe('pin_invalid')
        ->and(FactorsFixtures::events($user))->toBe(['pin_failed'])
        ->and(app(PinHasher::class)->check($user->id, FactorsFixtures::PIN, $user->refresh()->pin_hash))->toBeTrue();
});

it('renders a problem as problem+json for the API and as a 303 back with the flash for Inertia', function (): void {
    $json = AuthProblem::pinLocked(12)->render(request()->duplicate(server: ['HTTP_ACCEPT' => 'application/json']));
    $inertia = AuthProblem::pinLocked(12)->render(request()->duplicate(server: ['HTTP_X_INERTIA' => 'true']));

    expect($json->getStatusCode())->toBe(423)
        ->and($json->headers->get('Content-Type'))->toBe('application/problem+json')
        ->and(json_decode((string) $json->getContent(), true))->toMatchArray(['code' => 'pin_locked', 'minutes' => 12, 'status' => 423])
        ->and($inertia->getStatusCode())->toBe(303)
        ->and(session(AuthProblem::FLASH))->toBe(['code' => 'pin_locked', 'minutes' => 12]);
});
