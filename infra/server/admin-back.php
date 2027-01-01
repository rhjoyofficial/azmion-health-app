<?php

declare(strict_types=1);

/*
 * Lets one admin in again when too few admins are left to do it on the page (runbooks/admin-back.md). It goes around the rule of two
 * people, so it is no command of the app and no page: only who stands on the server as root can run it, and it refuses while two other
 * admins work. Without --do it only shows what it would do.
 *   docker exec -i dorodi-app-1 php -- <mail address of the admin> "<reason, ten letters or more>" [--do] < infra/server/admin-back.php
 */

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\DeviceSessionRevoker;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\StaffApprovals;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

const HOURS = 1;

$root = is_file('artisan') ? getcwd() : dirname((string) getcwd());
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$stop = function (string $words): never {
    fwrite(STDERR, "NOT DONE: {$words}\n");
    exit(1);
};
set_exception_handler(fn (Throwable $e) => $stop($e::class.' '.$e->getMessage()));

[$mail, $reason, $isReal] = [$argv[1] ?? '', trim($argv[2] ?? ''), ($argv[3] ?? '') === '--do'];
if ($mail === '' || mb_strlen($reason) < 10) {
    $stop('say the mail address of the admin and a reason of ten letters or more.');
}
$found = User::query()->where('email', $mail)->where('account_kind', 'staff')->get();
if ($found->count() !== 1) {
    $stop("{$found->count()} staff accounts have this mail address.");
}
$user = $found->sole();
$approvals = app(StaffApprovals::class);
if (! $approvals->holdsAdm($user->id)) {
    $stop('this account is no admin.');
}
if ($user->closed_at !== null || ! in_array($user->status, ['active', 'locked'], true)) {
    $stop('this account is closed.');
}
$others = array_filter(SecurityNotices::activeAdmins(), fn (User $one): bool => $one->id !== $user->id);
if (count($others) >= 2) {
    $stop('two other admins work: they do it on the page of this person (/admin/staff).');
}
echo "Admin: {$mail}, account {$user->status}, number ends with ".substr((string) $user->phone_enc, -3).'. Other admins: '.count($others).".\n";
if (! $isReal) {
    echo "Nothing was changed. Is this number in their hand now? Then again with --do.\n";
    exit(0);
}

DB::transaction(function () use ($user, $reason): void {
    $now = app(Clock::class)->now();
    $until = $now->addHours(HOURS);
    $account = User::query()->lockForUpdate()->findOrFail($user->id);
    $before = ['status' => $account->status];
    $account->forceFill(['status' => 'active', 'frozen_phone_hash' => null, 'pin_hash' => null, 'pin_reset_required' => false, 'pin_locked_until' => null])->save();
    $step = UserTwoFactor::query()->firstOrNew(['user_id' => $account->id]);
    $step->forceFill([
        'method' => 'pin', 'secret_enc' => null, 'pending_secret_enc' => null, 'recovery_codes_enc' => null, 'totp_last_step' => null, 'confirmed_at' => null,
        'enabled' => true, 'disabled_at' => null, 'disabled_reason' => null, 'enrol_until' => $until, 'enrol_opened_by' => $account->id,
    ])->save();
    app(ConsumeTicket::class)->voidAll($account->id, true);
    $out = app(DeviceSessionRevoker::class)->revokeAll($account->id);
    app(AuditLogger::class)->audit('account.admin_brought_back', $account, $before, [
        'status' => 'active', 'pin_hash' => AuditLogger::CHANGED, 'enrol_until' => $until, 'devices_signed_out_count' => count($out),
    ], "By hand on the server: {$reason}");
    SecurityNotices::sendToAdminsAfterCommit('security.second_step_reset');
});
echo "Done. {$mail} signs in at /admin/sign-in within ".HOURS." hour with the code on their phone, and sets a new PIN.\n";
