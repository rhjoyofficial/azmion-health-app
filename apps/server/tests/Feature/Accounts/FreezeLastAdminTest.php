<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\SecurityNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

// Verifier round 2, N9, owner decision of 17 Dec 2026 (plan-WP-07 B-N9). The "this was not me" link ALWAYS freezes
// the account, also when it is the only active admin: a stolen admin account that stays open is worse than a system
// without an admin for a while. The freeze ends every session, stops any phone move still open, writes the audit
// rows and tells the admins that are left; when none is left it writes a critical log line, and a server operator
// brings an admin back (runbook, WP-25). Staff can still never lock the last admin (R16): only the owner's link can.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** A finished phone move of this account on this surface; returns the freeze token from the old number's SMS. */
function n9MoveAndToken(User $user, Surface $surface): string
{
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    $started = app(StartPhoneChange::class)->handle($user, $surface, $new, 'bn');
    app(ConfirmPhoneChange::class)->handle($user, $surface, $started['ticket'], $started['requestId'],
        AccountsFlowsFixtures::codeFor($old), AccountsFlowsFixtures::codeFor($new), null);

    return (string) AccountsFlowsFixtures::freezeToken($old);
}

function n9Notices(User $user, string $key): int
{
    return DB::table('notifications')->where('user_id', $user->id)->where('template_key', $key)->count();
}

/** How many audit rows with this action the trail holds about this account. */
function n9Audits(User $user, string $action): int
{
    return count(array_keys(FactorsFixtures::audits($user->id), $action, true));
}

it('the freeze link locks the ONLY active admin on purpose: every session ends, the audit rows and a critical log line are written', function (): void {
    $admin = FlowsFixtures::login(['ADM'], 'totp');
    expect(SecurityNotices::activeAdmins())->toHaveCount(1);
    $token = n9MoveAndToken($admin, Surface::Admin);
    FlowsFixtures::webSession($admin, Surface::Admin);
    expect(DB::table('device_sessions')->where('user_id', $admin->id)->whereNull('revoked_at')->count())->toBeGreaterThan(0);
    Log::spy();

    $this->post("/freeze/{$token}")->assertOk()->assertInertia(fn ($page) => $page->where('state', 'done'));

    expect($admin->refresh()->status)->toBe('locked')
        ->and(SecurityNotices::activeAdmins())->toBe([])
        ->and(DB::table('device_sessions')->where('user_id', $admin->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $admin->id)->count())->toBe(0)
        ->and(n9Audits($admin, 'account.frozen_by_link'))->toBe(1)
        ->and(n9Audits($admin, 'support.task_queued'))->toBe(1)
        // The audit action is readable as it stands (audit values are stored hashed): this row is the alert record.
        ->and(n9Audits($admin, 'account.last_admin_frozen'))->toBe(1)
        ->and((string) DB::table('audit_logs')->where('subject_id', $admin->id)->where('action', 'account.last_admin_frozen')->value('reason'))
        ->toContain('server operator');
    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'last active admin')
        && ($context['user_id'] ?? null) === $admin->id
        && ! str_contains(json_encode([$message, $context]), substr((string) $admin->phone_enc, -10)));
});

it('staff can still never lock the last active admin; only the owner link can (R16 stands)', function (): void {
    $admin = FlowsFixtures::login(['ADM'], 'totp');
    $ops = FlowsFixtures::login(['OPS']);

    $problem = FactorsFixtures::problem(fn () => app(LockAccount::class)->handle($ops, $admin->id, 'test'));
    expect($problem?->problem)->toBe('not_found')
        ->and($admin->refresh()->status)->toBe('active');

    $second = FlowsFixtures::login(['ADM'], 'totp');
    app(LockAccount::class)->handle($admin, $second->id, 'test');
    $problem = FactorsFixtures::problem(fn () => app(LockAccount::class)->handle($second->refresh(), $admin->id, 'test'));
    expect($problem?->problem)->toBeIn(['last_admin', 'not_found'])
        ->and($admin->refresh()->status)->toBe('active');
});

it('the admins that are left are told about a freeze; no critical line while an admin is left', function (string $who): void {
    $other = FlowsFixtures::login(['ADM'], 'totp');
    $frozen = $who === 'admin' ? FlowsFixtures::login(['ADM'], 'totp') : FlowsFixtures::patient();
    $token = n9MoveAndToken($frozen, $who === 'admin' ? Surface::Admin : Surface::PatientApp);
    Log::spy();

    $this->post("/freeze/{$token}")->assertOk();

    expect($frozen->refresh()->status)->toBe('locked')
        ->and(n9Notices($other, 'security.account_frozen_by_link'))->toBe(1)
        // The frozen account itself gets its own notice, not the admins' one.
        ->and(n9Notices($frozen, 'security.account_frozen_by_link'))->toBe(0)
        ->and(n9Audits($frozen, 'account.frozen_by_link'))->toBe(1)
        ->and(n9Audits($frozen, 'support.task_queued'))->toBe(1)
        ->and(n9Audits($frozen, 'account.last_admin_frozen'))->toBe(0)
        ->and($other->refresh()->status)->toBe('active');
    Log::shouldNotHaveReceived('critical');
})->with(['admin', 'patient']);

it('a freeze stops a phone move that is still open: the request is rejected and its codes can no longer move the number', function (): void {
    $user = FlowsFixtures::patient();
    $token = n9MoveAndToken($user, Surface::PatientApp);
    $user->refresh();
    $now = (string) $user->phone_enc;
    // Whoever holds the account starts the next move before the owner presses the link.
    $next = FlowsFixtures::phone();
    $started = app(StartPhoneChange::class)->handle($user, Surface::PatientApp, $next, 'bn');
    $nowCode = AccountsFlowsFixtures::codeFor($now);
    $nextCode = AccountsFlowsFixtures::codeFor($next);

    $this->post("/freeze/{$token}")->assertOk();

    expect(DB::table('phone_change_requests')->where('id', $started['requestId'])->value('status'))->toBe('rejected')
        ->and(DB::table('phone_change_requests')->where('user_id', $user->id)->where('status', 'pending')->count())->toBe(0)
        ->and(DB::table('auth_tickets')->where('user_id', $user->id)->where('kind', 'phone_change')->whereNull('consumed_at')->count())->toBe(0);

    $refused = null;
    try {
        app(ConfirmPhoneChange::class)->handle($user->refresh(), Surface::PatientApp, $started['ticket'], $started['requestId'], $nowCode, $nextCode, null);
    } catch (Throwable $problem) {
        $refused = $problem;
    }
    expect($refused)->not->toBeNull()
        ->and($user->refresh()->phone_enc)->toBe($now)
        ->and($user->status)->toBe('locked');
});

it('seeds the notice to the admins in Bangla and English', function (): void {
    foreach (['bn', 'en'] as $locale) {
        $row = DB::table('notification_templates')->where('key', 'security.account_frozen_by_link')->where('channel', 'in_app')
            ->where('locale', $locale)->where('status', 'published')->first();
        expect($row)->not->toBeNull($locale)
            ->and((string) $row->body)->not->toContain('{{');
    }
});
