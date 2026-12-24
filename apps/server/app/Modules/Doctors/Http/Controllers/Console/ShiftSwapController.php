<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Console;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Doctors\Actions\Roster\Swap\AnswerShiftSwap;
use App\Modules\Doctors\Actions\Roster\Swap\DecideShiftSwap;
use App\Modules\Doctors\Actions\Roster\Swap\RequestShiftSwap;
use App\Modules\Doctors\Actions\Roster\Swap\WithdrawShiftSwap;
use App\Modules\Doctors\Http\Requests\Roster\SwapAnswerRequest;
use App\Modules\Doctors\Http\Requests\Roster\SwapAskRequest;
use App\Modules\Doctors\Http\Requests\Roster\SwapDecisionRequest;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** The swap part of DC-18 (plan-WP-11 decision 45): ask, answer, take back, and the decision of the shift's supervisor. */
final class ShiftSwapController
{
    public function store(SwapAskRequest $form, DutyShift $shift, RequestShiftSwap $ask): RedirectResponse
    {
        $ask->handle(self::reader($form), $shift, $form->kind(), $form->doctorId(), $form->note());

        return self::done('asked');
    }

    /** {shift} is a plain id here: the named colleague has no part in the shift (SwapAnswerRequest). */
    public function answer(SwapAnswerRequest $form, string $shift, DutyShiftSwapRequest $request, AnswerShiftSwap $answer): RedirectResponse
    {
        $answer->handle(self::reader($form), $request, $form->saysYes(), ETag::sent($form));

        return self::done($form->saysYes() ? 'accepted' : 'refused');
    }

    public function destroy(Request $form, DutyShift $shift, DutyShiftSwapRequest $request, WithdrawShiftSwap $withdraw): RedirectResponse
    {
        abort_unless($request->duty_shift_id === $shift->id, 404);
        $withdraw->handle(self::reader($form), $request);

        return self::done('withdrawn');
    }

    public function decide(SwapDecisionRequest $form, DutyShift $shift, DutyShiftSwapRequest $request, DecideShiftSwap $decide): RedirectResponse
    {
        $decide->handle(self::reader($form), $request, $form->approves(), $form->doctorId(), $form->reason(), ETag::sent($form));

        return self::done($form->approves() ? 'approved' : 'declined');
    }

    private static function done(string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("roster_swaps.toast.{$toast}")]);

        return redirect()->back(303, [], PublicUrl::to('/console/shifts'));
    }

    private static function reader(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
