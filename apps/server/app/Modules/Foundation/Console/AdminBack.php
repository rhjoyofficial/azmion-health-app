<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Console;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Phone\BdPhone;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\ActiveAdmins;
use App\Modules\Foundation\Support\DeviceSessionRevoker;
use App\Modules\Foundation\Support\NewStaffAccount;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\StaffApprovals;
use App\Modules\Foundation\Support\StaffTexts;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Lets one admin in again when too few admins are left to do it on the page (runbooks/admin-back.md). The page asks two people
 * (ResetSecondStep with StaffApprovals); this goes around them, so it refuses while two other admins work.
 */
#[Signature('admin:back {who : the mail address or the mobile number of the admin} {--reason= : ten letters or more, stays in the audit trail} {--do : do it, without it nothing changes}')]
#[Description('Let a locked-out admin in again when too few admins are left for the page')]
final class AdminBack extends Command
{
    use ByHand;

    private function look(): string
    {
        [$user, $others] = $this->find();

        return 'Admin: '.($user->email ?? 'no mail address').", account {$user->status}, number ends with ".self::lastThree($user->phone_enc).". Other admins: {$others}.";
    }

    private function change(string $reason): string
    {
        $phone = DB::transaction(function () use ($reason): ?string {
            // Every admin is held, so nobody is locked, unlocked or changed meanwhile; then every question is asked again.
            app(ActiveAdmins::class)->lockAll();
            $user = $this->find()[0];
            $this->open($user, $reason);

            return $user->phone_enc;
        }, 2);

        return 'Done. They sign in at '.StaffTexts::signInLink().' within '.self::HOURS.' hour with the code on the phone that ends with '
            .self::lastThree($phone).', and set a new PIN.';
    }

    private function open(User $user, string $reason): void
    {
        $now = app(Clock::class)->now();
        $until = $now->addHours(self::HOURS);
        $before = ['status' => $user->status];
        $user->forceFill(['status' => 'active', 'frozen_phone_hash' => null, 'pin_hash' => null, 'pin_reset_required' => false, 'pin_locked_until' => null])->save();
        UserTwoFactor::query()->firstOrNew(['user_id' => $user->id])->forceFill([
            'method' => 'pin', 'secret_enc' => null, 'pending_secret_enc' => null, 'recovery_codes_enc' => null, 'totp_last_step' => null, 'confirmed_at' => null,
            'enabled' => true, 'disabled_at' => null, 'disabled_reason' => null, 'enrol_until' => $until, 'enrol_opened_by' => $user->id,
        ])->save();
        // The wrong tries of today count no more, else the first slip with the new PIN locks the account again.
        app(SecondStepLock::class)->event($user->id, 'pin_reset', null, $now);
        app(ConsumeTicket::class)->voidAll($user->id, true);
        $out = app(DeviceSessionRevoker::class)->revokeAll($user->id);
        app(AuditLogger::class)->audit('account.admin_brought_back', $user, $before, [
            'status' => 'active', 'pin_hash' => AuditLogger::CHANGED, 'enrol_until' => $until, 'devices_signed_out_count' => count($out),
        ], $reason);
        SecurityNotices::sendToAdminsAfterCommit('security.second_step_reset');
    }

    /**
     * The one account this is about, and how many other admins can sign in.
     *
     * @return array{0: User, 1: int}
     *
     * @throws NotDone
     */
    private function find(): array
    {
        $who = $this->argument('who');
        $phone = BdPhone::tryParse($who);
        $found = User::query()->where('account_kind', 'staff')
            ->when($phone !== null, fn ($query) => $query->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, (string) $phone))))
            ->when($phone === null, fn ($query) => $query->where('email', NewStaffAccount::email($who)))
            ->get();
        if ($found->count() !== 1) {
            throw new NotDone("{$found->count()} staff accounts have this mail address or number.");
        }
        $user = $found->sole();
        if (! app(StaffApprovals::class)->holdsAdm($user->id)) {
            throw new NotDone('this account is no admin.');
        }
        if ($user->closed_at !== null || ! in_array($user->status, ['active', 'locked'], true)) {
            throw new NotDone('this account is closed.');
        }
        if (! is_string($user->phone_enc)) {
            throw new NotDone('this account has no phone number, so no code can reach it. Call the developer.');
        }
        // Who has no PIN yet cannot help on the page either.
        $others = app(ActiveAdmins::class)->othersThan($user->id);
        if ($others >= 2) {
            throw new NotDone('two other admins work: they do it on the page of this person (/admin/staff).');
        }

        return [$user, $others];
    }
}
