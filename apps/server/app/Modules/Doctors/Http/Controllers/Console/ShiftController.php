<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Console;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Doctors\Actions\Roster\AddShiftMember;
use App\Modules\Doctors\Actions\Roster\RemoveShiftMember;
use App\Modules\Doctors\Actions\Roster\SetDutyStatus;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Http\Requests\Roster\ConsoleMemberRequest;
use App\Modules\Doctors\Http\Requests\Roster\DutyStatusRequest;
use App\Modules\Doctors\Http\Support\OwnShifts;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * DC-18, the doctor's own shifts and duty switch (plan-WP-11 decisions 42 and 43). A supervisor changes here the duty
 * doctors of the shift they supervise, and reads of a colleague only the name.
 */
final class ShiftController
{
    public function index(Request $request, OwnShifts $shifts): Response
    {
        return Inertia::render('console/shifts/index', $shifts->page($request));
    }

    public function status(DutyStatusRequest $request, SetDutyStatus $set): RedirectResponse
    {
        $status = $request->status();
        $set->handle(self::reader($request), $status);
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('roster.toast.status.'.$status->value)]);

        return self::back();
    }

    public function addMember(ConsoleMemberRequest $request, DutyShift $shift, AddShiftMember $add): RedirectResponse
    {
        $add->handle(self::reader($request), $shift, (string) $request->validated('doctor_id'), MemberRole::DutyDoctor, ETag::sent($request), null);
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('roster.toast.member_added')]);

        return self::back();
    }

    public function removeMember(Request $request, DutyShift $shift, DutyShiftMember $member, RemoveShiftMember $remove): RedirectResponse
    {
        $remove->handle(self::reader($request), $shift, $member, ETag::sent($request), null);
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('roster.toast.member_removed')]);

        return self::back();
    }

    private static function reader(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private static function back(): RedirectResponse
    {
        return redirect()->back(303, [], PublicUrl::to('/console/shifts'));
    }
}
