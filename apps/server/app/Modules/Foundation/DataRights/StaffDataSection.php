<?php

declare(strict_types=1);

namespace App\Modules\Foundation\DataRights;

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\DeletionLines;
use App\Core\DataRights\UserDataSection;
use App\Core\Settings\Checks\AlarmPhones;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Models\StaffProfile;
use App\Modules\Foundation\Support\StaffApprovals;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * `staff.profile` (plan-WP-25 decision 8): the work name, title and BMDC number of a staff login, and the changes an admin asked for about
 * it. It has no person, so this is a user section: the runs of WP-08 never call it, the retention of `retention.operations.years` will.
 *
 * The rows stay, because the audit trail and other records point at them; the name and the number in them go. The phones of the alarm at
 * night are here too: such a row says of nobody whose it is and goes when an admin takes the phone off the list, so that comes first.
 */
final readonly class StaffDataSection implements UserDataSection
{
    public const string KEY = 'staff.profile';

    public const string FORMER = 'Former member of staff';

    public function __construct(private StaffApprovals $approvals, private Clock $clock) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['staff_profiles', 'staff_approvals', 'alarm_phones'];
    }

    public function exportForUser(string $userId): array
    {
        $profile = StaffProfile::query()->find($userId);
        $changes = DB::table('staff_approvals')->where('target_user_id', $userId)->orderBy('created_at')->orderBy('id')
            ->get(['action', 'reason', 'status', 'created_at', 'decided_at'])->map(static fn (object $row): array => (array) $row)->all();

        return array_filter([
            'profile' => $profile?->only(['display_name', 'title', 'bmdc_number']),
            'changes' => $changes,
        ]);
    }

    public function eraseForUser(string $userId, ErasureRun $run): void
    {
        DB::transaction(function () use ($userId, $run): void {
            $user = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            if (DB::table('user_roles')->where('user_id', $userId)->whereNull('revoked_at')->exists()) {
                throw new RuntimeException('a login that still has a role cannot be erased: take its roles away first');
            }
            if ($user->phone_enc !== null && DB::table('alarm_phones')->whereRaw("phone_hash = decode(?, 'hex')", [AlarmPhones::proofOf($user->phone_enc)])->exists()) {
                throw new RuntimeException('the alarm at night still rings this phone: an admin takes it off the list first');
            }
            $now = $this->clock->now();
            $profiles = DB::table('staff_profiles')->where('user_id', $userId)->where('display_name', '<>', self::FORMER)
                ->update(['display_name' => self::FORMER, 'title' => null, 'bmdc_number' => null, 'updated_at' => $now->format('Y-m-d H:i:s.uP')]);
            // Nobody decides a change of somebody who is gone, and an open one keeps its number: closed first, with its line in the audit log.
            foreach (StaffApproval::query()->where('target_user_id', $userId)->where('status', 'pending')->orderBy('id')->lockForUpdate()->get() as $waiting) {
                $this->approvals->close($waiting, 'expired', null, $now);
            }
            $approvals = DB::select('UPDATE staff_approvals SET new_phone_enc = NULL WHERE target_user_id = ? AND new_phone_enc IS NOT NULL RETURNING id', [$userId]);

            DeletionLines::write($run, 'staff_profiles', $profiles === 0 ? [] : [$userId => null], $now, 'anonymised');
            DeletionLines::write($run, 'staff_approvals', array_fill_keys(array_map(static fn (object $row): string => (string) data_get($row, 'id'), $approvals), null), $now, 'anonymised');
        });
    }
}
