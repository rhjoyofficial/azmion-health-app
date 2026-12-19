<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Foundation\Actions\ResetPin;
use App\Modules\Foundation\Actions\VerifyPin;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Support\PinHasher;
use App\Modules\Foundation\Support\PinResetCooloff;
use Illuminate\Support\Facades\DB;
use Tests\Support\FactorsFixtures;

/*
 * PIN reset by phone code (FL-02, spec/03 6.3; plan-WP-07 R1, R2): patient side only, pin.resets_per_7_days, the
 * lock and the forced reset cleared, every other device signed out with its tokens, the cool-off helper.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    FactorsFixtures::boot();
});

it('resets a patient PIN: new hash, lock and forced reset cleared, pin_reset_at, event and audit', function (): void {
    $user = FactorsFixtures::user(['PAT']);
    DB::table('users')->where('id', $user->id)->update(['pin_reset_required' => true, 'pin_locked_until' => '2027-01-15 06:20:00+00']);

    app(ResetPin::class)->handle($user->refresh(), FactorsFixtures::OTHER_PIN, FactorsFixtures::OTHER_PIN);

    $user->refresh();
    expect(app(PinHasher::class)->check($user->id, FactorsFixtures::OTHER_PIN, $user->pin_hash))->toBeTrue()
        ->and($user->pin_reset_required)->toBeFalse()
        ->and($user->pin_locked_until)->toBeNull()
        ->and($user->pin_reset_at?->toIso8601ZuluString())->toBe('2027-01-15T06:00:00Z')
        ->and(FactorsFixtures::events($user))->toContain('pin_reset')
        ->and(FactorsFixtures::audits($user->id))->toContain('pin.reset');
    app(VerifyPin::class)->handle($user, FactorsFixtures::OTHER_PIN);
});

it('signs out every other device: revoked, trust dropped, API tokens deleted at once (R2); the reset device stays', function (): void {
    $user = FactorsFixtures::user(['PAT']);
    $here = FactorsFixtures::device($user);
    $phone = DeviceSession::factory()->create(['user_id' => $user->id, 'push_token_enc' => 'push-token', 'trust_token_hash' => random_bytes(32), 'trusted_at' => now()]);
    $token = $user->createToken('patient-app', ['app:patient']);
    DB::table('personal_access_tokens')->where('id', $token->accessToken->getKey())->update(['device_session_id' => $phone->id]);

    app(ResetPin::class)->handle($user, FactorsFixtures::OTHER_PIN, FactorsFixtures::OTHER_PIN, keepDeviceSessionId: $here->id);

    $phone->refresh();
    expect($phone->revoked_at)->not->toBeNull()
        ->and($phone->trust_token_hash)->toBeNull()
        ->and($phone->push_token_enc)->toBeNull()
        ->and(DB::table('personal_access_tokens')->where('device_session_id', $phone->id)->count())->toBe(0)
        ->and($here->refresh()->revoked_at)->toBeNull()
        ->and(FactorsFixtures::events($user, 'device_revoked'))->toHaveCount(1);
});

it('never resets a staff, doctor or partner second step by SMS: 423 ask_admin (R1)', function (string $role): void {
    $user = FactorsFixtures::user([$role]);

    $problem = FactorsFixtures::problem(fn () => app(ResetPin::class)->handle($user, FactorsFixtures::OTHER_PIN, FactorsFixtures::OTHER_PIN));

    expect($problem?->problem)->toBe('ask_admin')
        ->and(app(PinHasher::class)->check($user->id, FactorsFixtures::PIN, $user->refresh()->pin_hash))->toBeTrue();
})->with(['OPS', 'DOC', 'PU']);

it('allows pin.resets_per_7_days resets in 7 days, then 429 pin_resets_exhausted; a week later again', function (): void {
    $user = FactorsFixtures::user(['PAT']);
    $pins = ['730158', '582049', '914372', '268531'];
    foreach (array_slice($pins, 0, 3) as $pin) {
        $this->clock->advance('1 hour');
        app(ResetPin::class)->handle($user, $pin, $pin);
    }

    $this->clock->advance('1 hour');
    $problem = FactorsFixtures::problem(fn () => app(ResetPin::class)->handle($user, $pins[3], $pins[3]));
    expect($problem?->problem)->toBe('pin_resets_exhausted')->and($problem?->status)->toBe(429);

    $this->clock->advance('7 days');
    app(ResetPin::class)->handle($user, $pins[3], $pins[3]);
    expect(app(PinHasher::class)->check($user->id, $pins[3], $user->refresh()->pin_hash))->toBeTrue();
});

it('checks the new PIN like any PIN', function (): void {
    $user = FactorsFixtures::user(['PAT']);

    expect(FactorsFixtures::problem(fn () => app(ResetPin::class)->handle($user, '123456', '123456'))?->problem)->toBe('pin_too_easy')
        ->and(FactorsFixtures::problem(fn () => app(ResetPin::class)->handle($user, '730158', '730159'))?->problem)->toBe('pin_mismatch');
});

it('reports the cool-off for security.pin_reset_cooloff_hours after a reset (for WP-16 and WP-25)', function (): void {
    $user = FactorsFixtures::user(['PAT']);
    $cooloff = app(PinResetCooloff::class);
    expect($cooloff->active($user))->toBeFalse()->and($cooloff->endsAt($user))->toBeNull();

    app(ResetPin::class)->handle($user, FactorsFixtures::OTHER_PIN, FactorsFixtures::OTHER_PIN);
    $user->refresh();

    expect($cooloff->active($user))->toBeTrue()
        ->and($cooloff->endsAt($user)?->toIso8601ZuluString())->toBe('2027-01-16T06:00:00Z');
    $this->clock->advance('23 hours 59 minutes');
    expect($cooloff->active($user))->toBeTrue();
    $this->clock->advance('1 minute');
    expect($cooloff->active($user))->toBeFalse();
});
