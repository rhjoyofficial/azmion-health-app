<?php

declare(strict_types=1);

use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Actions\UnlockAccount;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

// plan-WP-07 decision 38, R2, R16: locking an account (who, the reason, every device out, the audit, the notice).

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    $this->lock = app(LockAccount::class);
});

it('locks with a reason in one go: status, every device out and its tokens gone, the event, the audit and the notice (R2)', function (): void {
    $admin = FactorsFixtures::user(['ADM']);
    $user = FlowsFixtures::patient();
    [, $deviceId] = FlowsFixtures::appToken($user);

    $this->lock->handle($admin, $user->id, 'Reported stolen phone');

    $audit = DB::table('audit_logs')->where('subject_id', $user->id)->where('action', 'account.locked')->sole();
    expect($user->refresh()->status)->toBe('locked')
        ->and(FlowsFixtures::tokens($deviceId))->toBe(0)
        ->and(DB::table('device_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(FactorsFixtures::events($user, 'account_locked'))->toHaveCount(1)
        ->and($audit->reason)->toBe('Reported stolen phone')
        ->and(DB::table('notifications')->where('user_id', $user->id)->where('template_key', 'security.account_locked')->count())->toBe(1);
});

it('lets OPS lock patient-side and partner accounts only; ADM anyone (R16)', function (string $actorRole, string $targetRole, bool $allowed): void {
    $actor = FactorsFixtures::user([$actorRole]);
    $target = FactorsFixtures::user([$targetRole]);
    FactorsFixtures::user(['ADM']);

    $problem = FactorsFixtures::problem(fn () => $this->lock->handle($actor, $target->id, 'Abuse report'));

    expect($problem?->problem)->toBe($allowed ? null : 'not_found')
        ->and($target->refresh()->status)->toBe($allowed ? 'locked' : 'active');
})->with([
    ['OPS', 'PAT', true], ['OPS', 'FAD', true], ['OPS', 'PU', true], ['OPS', 'DOC', false], ['OPS', 'OPS', false], ['OPS', 'ADM', false],
    ['ADM', 'PAT', true], ['ADM', 'DOC', true], ['ADM', 'OPS', true], ['ADM', 'ADM', true],
    ['FIN', 'PAT', false], ['DOC', 'PAT', false],
]);

it('never locks oneself (403 cannot_lock_self) and an unknown id is 404 not_found', function (): void {
    $admin = FactorsFixtures::user(['ADM']);
    FactorsFixtures::user(['ADM']);

    expect(FactorsFixtures::problem(fn () => $this->lock->handle($admin, $admin->id, 'Testing'))?->problem)->toBe('cannot_lock_self')
        ->and(FactorsFixtures::problem(fn () => $this->lock->handle($admin, (string) Str::uuid7(), 'Testing'))?->status)->toBe(404);
});

it('never locks the last active admin (409 last_admin)', function (): void {
    // The only way to meet the rule through the Action: the acting admin is no longer active (locked meanwhile), so
    // the target is the last active ADM. Two admins locking each other at once is FlowsRaceTest's.
    $actor = FactorsFixtures::user(['ADM']);
    $actor->forceFill(['status' => 'locked'])->save();
    $last = FactorsFixtures::user(['ADM']);

    $problem = FactorsFixtures::problem(fn () => $this->lock->handle($actor->refresh(), $last->id, 'Last one'));

    expect($problem?->problem)->toBe('last_admin')
        ->and($problem?->status)->toBe(409)
        ->and($last->refresh()->status)->toBe('active')
        ->and(FactorsFixtures::audits($last->id))->not->toContain('account.locked');
});

it('the HTTP lock: the reason is required, the route needs foundation.users.lock, the answer is the locked id', function (): void {
    $ops = FlowsFixtures::login(['OPS']);
    [$token] = FlowsFixtures::appToken($ops, Surface::DoctorApp);
    $patient = FlowsFixtures::patient();
    $auth = ['Authorization' => "Bearer {$token}"];

    $this->postJson("/api/v1/admin/users/{$patient->id}/lock", [], $auth)->assertStatus(422)
        ->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('code', 'validation_failed');
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/admin/users/{$patient->id}/lock", ['reason' => 'Abuse report'], $auth)->assertOk()
        ->assertJsonPath('data.id', $patient->id)->assertJsonPath('data.status', 'locked');

    [$patientToken] = FlowsFixtures::appToken(FlowsFixtures::patient());
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/admin/users/{$ops->id}/lock", ['reason' => 'Abuse report'], ['Authorization' => "Bearer {$patientToken}"])->assertForbidden();
});

it('a locked account cannot sign in, and unlock brings it back with an audit row', function (): void {
    $admin = FactorsFixtures::user(['ADM']);
    FactorsFixtures::user(['ADM']);
    $user = FlowsFixtures::patient();
    $this->lock->handle($admin, $user->id, 'Reported stolen phone');

    $this->postJson('/api/v1/auth/otp/request', ['phone' => (string) $user->phone_enc])->assertStatus(202);
    $this->postJson('/api/v1/auth/otp/verify', ['phone' => (string) $user->phone_enc, 'code' => FlowsFixtures::code((string) $user->phone_enc) ?? '000000'])
        ->assertJsonPath('next_step', 'second_step');

    app(UnlockAccount::class)->handle($admin, $user->id, 'Owner verified at the desk');

    expect($user->refresh()->status)->toBe('active')
        ->and(FactorsFixtures::audits($user->id))->toContain('account.unlocked');
});

it('a locked patient who passes the second step is told account_locked, never signed in (R16)', function (): void {
    $admin = FactorsFixtures::user(['ADM']);
    $user = FlowsFixtures::patient();
    $this->lock->handle($admin, $user->id, 'Reported stolen phone');

    $answer = FlowsFixtures::apiSignIn($user);

    expect($answer->json('token'))->toBeNull()
        ->and($answer->json('code'))->toBe('account_locked')
        ->and($answer->status())->toBe(423);
});
