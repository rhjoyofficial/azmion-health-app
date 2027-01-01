<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Foundation\Models\UserTwoFactor;
use Carbon\CarbonImmutable;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccessFixtures;
use Tests\Support\FlowsFixtures;

/*
 * admin:back (plan-WP-25): lets one admin in again when too few are left to do it on the page. It goes around the rule of two people,
 * so it refuses while two other admins work. Without --do it only shows what it would do.
 */

const ADMIN_BACK_PHONE = '+8801712345678';

const ADMIN_BACK_MAIL = 'rahima@example.com';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = FlowsFixtures::login(['ADM'], phone: ADMIN_BACK_PHONE);
    $this->admin->forceFill([
        'email' => ADMIN_BACK_MAIL, 'status' => 'locked', 'pin_reset_required' => true, 'pin_locked_until' => CarbonImmutable::now()->addHour(),
        'frozen_phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801812345678'),
    ])->save();
});

/**
 * @param  array<string, string|bool|null>  $with
 * @return array{0: int, 1: string} the exit code and what it printed
 */
function adminBackRun(array $with = []): array
{
    $code = Artisan::call('admin:back', $with + ['who' => ADMIN_BACK_MAIL, '--reason' => 'Lost the phone, called back', '--do' => true]);

    return [$code, Artisan::output()];
}

/** @return array<string, mixed> everything the command may change */
function adminBackState(User $admin): array
{
    return [
        'user' => (array) DB::table('users')->where('id', $admin->id)->first(['status', 'pin_reset_required', 'pin_locked_until', 'updated_at']),
        'step' => (array) DB::table('user_two_factor')->where('user_id', $admin->id)->first(['method', 'enabled', 'enrol_until', 'updated_at']),
        'open' => DB::table('device_sessions')->where('user_id', $admin->id)->whereNull('revoked_at')->count(),
        'rows' => array_map(fn (string $table): int => DB::table($table)->count(), ['audit_logs', 'message_logs', 'notifications', 'auth_events', 'user_roles']),
    ];
}

it('opens one hour for a new PIN and ends everything that was open', function (string $who): void {
    $other = FlowsFixtures::login(['ADM']);
    AccessFixtures::signIn($this->admin);
    UserTwoFactor::query()->where('user_id', $this->admin->id)->sole()->forceFill(['method' => 'totp', 'secret_enc' => 'JBSWY3DPEHPK3PXP', 'recovery_codes_enc' => 'x'])->save();
    DB::table('auth_tickets')->insert([
        'user_id' => $this->admin->id, 'kind' => 'pin_reset', 'surface' => 'admin', 'account_kind' => 'staff',
        'ticket_hash' => DB::raw("decode(repeat('ab', 32), 'hex')"), 'phone_hash' => DB::raw("decode(repeat('cd', 32), 'hex')"),
        'expires_at' => CarbonImmutable::now()->addHour(),
    ]);
    [$code, $out] = adminBackRun(['who' => $who]);

    $user = $this->admin->refresh();
    $step = DB::table('user_two_factor')->where('user_id', $user->id)->sole();
    $audits = AccessFixtures::audits('account.admin_brought_back');
    expect($code)->toBe(0, $out)
        ->and($out)->toContain('Done.')
        ->and($user->status)->toBe('active')
        ->and($user->pin_hash)->toBeNull()
        ->and($user->pin_reset_required)->toBeFalse()
        ->and($user->pin_locked_until)->toBeNull()
        ->and(DB::table('users')->where('id', $user->id)->value('frozen_phone_hash'))->toBeNull()
        ->and($step->method)->toBe('pin')
        ->and($step->secret_enc)->toBeNull()
        ->and($step->recovery_codes_enc)->toBeNull()
        ->and(CarbonImmutable::parse($step->enrol_until)->equalTo(CarbonImmutable::now()->addHour()))->toBeTrue()
        ->and(DB::table('device_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('auth_tickets')->where('user_id', $user->id)->whereNull('consumed_at')->count())->toBe(0)
        ->and(DB::table('auth_events')->where('user_id', $user->id)->where('event', 'pin_reset')->count())->toBe(1)
        ->and($audits)->toHaveCount(1)
        ->and($audits[0]->subject_id)->toBe($user->id)
        ->and($audits[0]->reason)->toContain('Lost the phone, called back')
        ->and(AccessFixtures::notices($other, 'security.second_step_reset'))->toBe(1);
})->with(['by mail' => 'Rahima@example.com', 'by phone' => '01712-345678']);

it('changes nothing without --do and shows the account', function (): void {
    FlowsFixtures::login(['ADM']);
    $before = adminBackState($this->admin);
    [$code, $out] = adminBackRun(['--do' => false]);

    expect($code)->toBe(0)
        ->and($out)->toContain('Nothing was changed')->toContain('locked')->toContain('678')->toContain('Other admins: 1')
        ->and(adminBackState($this->admin))->toBe($before);
});

it('prints, logs and audits no full number', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $one) use (&$logged): void {
        $logged[] = $one->message.json_encode($one->context);
    });
    $out = adminBackRun(['who' => '01712345678', '--do' => false])[1].adminBackRun(['who' => '01712345678'])[1].adminBackRun(['who' => '01712345679'])[1];
    $audits = DB::table('audit_logs')->selectRaw("coalesce(before::text, '') || coalesce(after::text, '') || coalesce(reason, '') AS line")->pluck('line')->implode("\n");

    expect($out)->toContain('678')
        ->and($out.implode("\n", $logged).$audits)->not->toContain('171234567');
});

it('refuses, and changes nothing', function (Closure $change, string $word): void {
    $with = $change($this->admin) ?? [];
    $before = adminBackState($this->admin);
    [$code, $out] = adminBackRun($with);

    expect($code)->toBe(1)
        ->and($out)->toContain('NOT DONE')->toContain($word)
        ->and(adminBackState($this->admin))->toBe($before);
})->with([
    'no reason' => [fn (): array => ['--reason' => null], 'ten letters'],
    'a short reason' => [fn (): array => ['--reason' => ' too short '], 'ten letters'],
    'a number in the reason' => [fn (): array => ['--reason' => 'called back on +88 01712 345678'], 'phone number'],
    'an unknown address' => [fn (): array => ['who' => 'nobody@example.com'], '0 staff accounts'],
    'an account without a number' => [function (User $admin): void {
        $admin->forceFill(['phone_enc' => null, 'phone_hash' => null])->save();
    }, 'no phone number'],
    'no admin' => [function (): array {
        FlowsFixtures::login(['OPS'])->forceFill(['email' => 'ops@example.com'])->save();

        return ['who' => 'ops@example.com'];
    }, 'no admin'],
    'the role was taken away' => [function (User $admin): void {
        DB::table('user_roles')->where('user_id', $admin->id)->update(['revoked_at' => CarbonImmutable::now()]);
    }, 'no admin'],
    'a closed account' => [function (User $admin): void {
        $admin->forceFill(['status' => 'closed', 'frozen_phone_hash' => null, 'closed_at' => CarbonImmutable::now()])->save();
    }, 'closed'],
    'a closed account that was locked' => [function (User $admin): void {
        $admin->forceFill(['closed_at' => CarbonImmutable::now()])->save();
    }, 'closed'],
    'two other admins work' => [function (): void {
        FlowsFixtures::login(['ADM']);
        FlowsFixtures::login(['ADM']);
    }, 'two other admins work'],
]);

it('does not count a locked admin among those who work', function (): void {
    FlowsFixtures::login(['ADM']);
    FlowsFixtures::login(['ADM'])->forceFill(['status' => 'locked'])->save();

    expect(adminBackRun()[0])->toBe(0);
});

it('does not count an admin who cannot sign in: no PIN yet, or a window that is still open', function (array $account, array $step): void {
    FlowsFixtures::login(['ADM']);
    $other = FlowsFixtures::login(['ADM']);
    $other->forceFill($account)->save();
    UserTwoFactor::query()->where('user_id', $other->id)->sole()->forceFill($step === [] ? [] : [...$step, 'enrol_opened_by' => $other->id])->save();

    expect(adminBackRun()[0])->toBe(0);
})->with([
    'no PIN' => [['pin_hash' => null], []],
    'an open window' => [[], ['enrol_until' => '2027-01-15 12:00+00']],
]);

it('asks again behind the lock: what changed after the first look counts', function (): void {
    $changed = false;
    // The first statement of the change: a second admin came back between the look and the lock.
    DB::listen(function ($query) use (&$changed): void {
        if (! $changed && str_starts_with($query->sql, 'UPDATE users SET updated_at = updated_at')) {
            $changed = true;
            FlowsFixtures::login(['ADM']);
            FlowsFixtures::login(['ADM']);
        }
    });
    [$code, $out] = adminBackRun();

    expect($changed)->toBeTrue()
        ->and($code)->toBe(1)
        ->and($out)->toContain('two other admins work')
        ->and($this->admin->refresh()->status)->toBe('locked')
        ->and(AccessFixtures::audits('account.admin_brought_back'))->toBe([]);
});

it('leads to a signed-in admin with a new PIN', function (): void {
    adminBackRun();
    $this->clock->advance('10 minutes');

    FlowsFixtures::webSignIn($this->admin->refresh(), 'admin', pin: null)->assertRedirect('/admin/sign-in/gates/set-pin');
    $this->post('/admin/sign-in/gates/set-pin', ['pin' => '927361', 'pin_confirmation' => '927361'])->assertRedirect('/admin');

    $this->assertAuthenticatedAs($this->admin);
    expect($this->admin->refresh()->pin_hash)->not->toBeNull();
    $this->get('/admin/staff')->assertOk();
});

it('lets nobody in once the hour is over', function (): void {
    adminBackRun();
    $this->clock->advance('61 minutes');

    FlowsFixtures::webSignIn($this->admin->refresh(), 'admin', pin: null);
    $this->assertGuest();
    $this->post('/admin/sign-in/gates/set-pin', ['pin' => '927361', 'pin_confirmation' => '927361']);
    expect($this->admin->refresh()->pin_hash)->toBeNull();
});
