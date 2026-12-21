<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Sample\SampleMode;
use App\Core\Sample\SampleModeRefusal;
use App\Models\User;
use App\Modules\Foundation\Models\StaffProfile;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\AccessProblem;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\SecurityNotices;
use Illuminate\Support\Facades\DB;

/**
 * The BMDC number of a staff member (plan-WP-09 decision 35, review R18; PUT /admin/staff/{user}/bmdc). Half of the
 * right to author and publish clinical rule data (NamedMedicalLeads), so: ADM, a fresh step-up, a reason, never on the
 * own profile (cannot_change_own_bmdc, 403), the profile version (decision 53), one audit row with the old and new
 * number, a notice to every admin. Typed in any case, kept in upper case; 3 to 20 of A-Z, 0-9 and "-" (bmdc_invalid);
 * empty clears it. The sample rule of doctors (SampleMode::assertBmdcAllowed): a real-looking number is refused for a
 * sample account, and for anyone while sample mode is on (bmdc_sample_only). Returns the new version.
 */
final class SetStaffBmdc
{
    public const string PATTERN = '/\A[A-Z0-9-]{3,20}\z/';

    public function __construct(
        private readonly AccessGuard $guard,
        private readonly SampleMode $sample,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws AccessProblem|StaleWrite */
    public function handle(User $actor, User $target, ?string $number, ?string $version, string $reason): string
    {
        $reason = $this->guard->check($actor, PermissionKeys::ROLES_MANAGE, $reason);
        $this->guard->staffTarget($target);
        if ($actor->id === $target->id) {
            throw new AccessProblem('cannot_change_own_bmdc', 403, 'bmdcNumber');
        }
        $number = strtoupper(trim((string) $number));
        $number = $number === '' ? null : $number;
        if ($number !== null) {
            if (preg_match(self::PATTERN, $number) !== 1) {
                throw new AccessProblem('bmdc_invalid', 422, 'bmdcNumber');
            }
            try {
                $this->sample->assertBmdcAllowed($number, (bool) $target->is_sample);
            } catch (SampleModeRefusal) {
                throw new AccessProblem('bmdc_sample_only', 422, 'bmdcNumber');
            }
        }

        return DB::transaction(function () use ($actor, $target, $number, $version, $reason): string {
            $profile = StaffProfile::query()->find($target->id) ?? throw new AccessProblem('profile_missing', 409, 'bmdcNumber');
            $current = ETag::check('staff_profiles', $target->id, $version, key: 'user_id');
            $profile->refresh();
            $before = $profile->bmdc_number;
            if ($before === $number) {
                return $current;
            }
            DB::table('staff_profiles')->where('user_id', $target->id)->update(['bmdc_number' => $number, 'updated_by' => $actor->id]);
            $next = ETag::touch('staff_profiles', $target->id, key: 'user_id');
            $this->audit->audit('staff.bmdc_changed', $profile, ['bmdc_number' => $before], ['bmdc_number' => $number], $reason);
            SecurityNotices::sendToAdminsAfterCommit('security.staff_bmdc_changed');

            return $next;
        }, 2);
    }
}
