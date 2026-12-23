<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Admin;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Doctors\Actions\Roster\AddShiftMember;
use App\Modules\Doctors\Actions\Roster\CancelShift;
use App\Modules\Doctors\Actions\Roster\CopyRosterWeek;
use App\Modules\Doctors\Actions\Roster\DeleteDraftShift;
use App\Modules\Doctors\Actions\Roster\PublishShift;
use App\Modules\Doctors\Actions\Roster\RemoveShiftMember;
use App\Modules\Doctors\Actions\Roster\SaveShift;
use App\Modules\Doctors\Actions\Roster\Swap\DecideShiftSwap;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Http\Requests\Roster\CopyWeekRequest;
use App\Modules\Doctors\Http\Requests\Roster\PublishShiftRequest;
use App\Modules\Doctors\Http\Requests\Roster\RosterMemberRequest;
use App\Modules\Doctors\Http\Requests\Roster\RosterReasonRequest;
use App\Modules\Doctors\Http\Requests\Roster\SaveShiftRequest;
use App\Modules\Doctors\Http\Requests\Roster\SwapDecisionRequest;
use App\Modules\Doctors\Http\Support\RosterPage;
use App\Modules\Doctors\Http\Support\RosterView;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Doctors\Support\DoctorProblem;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AD-14, the duty roster of operations (plan-WP-11 decisions 40 to 42). The Actions ask again who may and check the
 * version of the shift the page showed.
 */
final class RosterController
{
    public function __construct(private readonly RosterView $view) {}

    public function index(Request $request, RosterPage $page): Response
    {
        return Inertia::render('admin/roster/index', $page->props($request));
    }

    public function store(SaveShiftRequest $request, SaveShift $save): RedirectResponse
    {
        return $this->answer('roster.toast.created', fn () => $save->handle(self::actor($request), null, $request->kind(), $request->specialityId(),
            $request->startsAt(), $request->endsAt(), null, $request->reason()));
    }

    public function update(SaveShiftRequest $request, DutyShift $shift, SaveShift $save): RedirectResponse
    {
        return $this->answer('roster.toast.saved', fn () => $save->handle(self::actor($request), $shift, $request->kind(), $request->specialityId(),
            $request->startsAt(), $request->endsAt(), ETag::sent($request), $request->reason()));
    }

    public function destroy(RosterReasonRequest $request, DutyShift $shift, DeleteDraftShift $delete): RedirectResponse
    {
        return $this->answer('roster.toast.deleted', fn () => $delete->handle(self::actor($request), $shift, ETag::sent($request), $request->reason()));
    }

    public function addMember(RosterMemberRequest $request, DutyShift $shift, AddShiftMember $add): RedirectResponse
    {
        return $this->answer('roster.toast.member_added', fn () => $add->handle(self::actor($request), $shift, (string) $request->validated('doctor_id'),
            MemberRole::from((string) $request->validated('role')), ETag::sent($request), $request->reason()));
    }

    public function removeMember(RosterReasonRequest $request, DutyShift $shift, DutyShiftMember $member, RemoveShiftMember $remove): RedirectResponse
    {
        return $this->answer('roster.toast.member_removed', fn () => $remove->handle(self::actor($request), $shift, $member, ETag::sent($request), $request->reason()));
    }

    public function publish(PublishShiftRequest $request, DutyShift $shift, PublishShift $publish): RedirectResponse
    {
        return $this->answer('roster.toast.published', fn () => $publish->handle(self::actor($request), $shift, $request->boolean('confirm'), ETag::sent($request), $request->reason()));
    }

    public function cancel(RosterReasonRequest $request, DutyShift $shift, CancelShift $cancel): RedirectResponse
    {
        return $this->answer('roster.toast.cancelled', fn () => $cancel->handle(self::actor($request), $shift, ETag::sent($request), $request->reason()));
    }

    /** The tab "Swap requests" (group E2, decision 45). */
    public function decideSwap(SwapDecisionRequest $form, DutyShiftSwapRequest $request, DecideShiftSwap $decide): RedirectResponse
    {
        return $this->answer('roster_swaps.toast.'.($form->approves() ? 'approved' : 'declined'),
            fn () => $decide->handle(self::actor($form), $request, $form->approves(), $form->doctorId(), $form->reason(), ETag::sent($form)));
    }

    /** Opens the new week. Who was left out is in the session for one page, never in the address (review L6). */
    public function copyWeek(CopyWeekRequest $request, CopyRosterWeek $copy): RedirectResponse
    {
        $to = (string) $request->validated('to');
        $answer = $copy->handle(self::actor($request), (string) $request->validated('from'), $to, $request->reason());
        $request->session()->flash(RosterPage::LEFT_OUT, $answer['leftOut']);
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('roster.toast.copied', ['count' => $answer['made']])]);

        return new RedirectResponse(PublicUrl::to('/admin/roster?week='.$to), 303);
    }

    /** Back to the week the planner was on. A refusal takes the times that stand in the way along, once. */
    private function answer(string $toast, Closure $work): RedirectResponse
    {
        try {
            $work();
        } catch (DoctorProblem $e) {
            if ($e->facts !== []) {
                $doctorId = $e->facts['doctorId'] ?? null;
                Inertia::flash('rosterRefused', [
                    'problem' => $e->problem,
                    'doctorName' => is_string($doctorId) ? $this->view->names([$doctorId])[$doctorId] ?? null : null,
                    'times' => $e->facts['times'] ?? [],
                    'freeTimesRemoved' => $e->facts['freeTimesRemoved'] ?? [],
                ]);
            }
            throw $e;
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($toast)]);

        return redirect()->back(303, [], PublicUrl::to('/admin/roster'));
    }

    private static function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
