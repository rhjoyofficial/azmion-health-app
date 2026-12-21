<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Foundation\Models\StaffProfile;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The work name and title of a staff or partner account (plan-WP-09 decision 35, PATCH /admin/staff/{user}): ADM
 * (foundation.roles.manage) and a reason; a name of 2 to 80 characters after trim, a title of at most 80. The profile
 * row's version (key user_id, decision 53) guards the save: the table is whole-row versioned, so a saved BMDC number
 * makes an open name form stale too (accepted). An account without a profile gets its first one from a page that
 * showed no version. One audit row with the old and the new name. Returns the new version.
 */
final class UpdateStaffProfile
{
    public function __construct(
        private readonly AccessGuard $guard,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws StaleWrite|ValidationException */
    public function handle(User $actor, User $target, string $name, ?string $title, ?string $version, string $reason): string
    {
        $reason = $this->guard->check($actor, PermissionKeys::ROLES_MANAGE, $reason, stepUp: false);
        $this->guard->staffTarget($target);
        $name = InviteStaff::name($name);
        $title = InviteStaff::title($title);

        return DB::transaction(function () use ($actor, $target, $name, $title, $version, $reason): string {
            $profile = StaffProfile::query()->find($target->id);
            if ($profile === null) {
                if ($version !== null && $version !== '') {
                    throw new StaleWrite;
                }
                $profile = StaffProfile::query()->create([
                    'user_id' => $target->id, 'display_name' => $name, 'title' => $title,
                    'created_by' => $actor->id, 'updated_by' => $actor->id,
                ]);
                $this->audit->audit('staff.profile_changed', $profile, [], ['display_name' => $name, 'title' => $title], $reason);

                return (string) ETag::of('staff_profiles', $target->id, key: 'user_id');
            }

            ETag::check('staff_profiles', $target->id, $version, key: 'user_id');
            $profile->refresh();
            $before = ['display_name' => $profile->display_name, 'title' => $profile->title];
            DB::table('staff_profiles')->where('user_id', $target->id)->update([
                'display_name' => $name, 'title' => $title, 'updated_by' => $actor->id,
            ]);
            $next = ETag::touch('staff_profiles', $target->id, key: 'user_id');
            $this->audit->audit('staff.profile_changed', $profile, $before, ['display_name' => $name, 'title' => $title], $reason);

            return $next;
        }, 2);
    }
}
