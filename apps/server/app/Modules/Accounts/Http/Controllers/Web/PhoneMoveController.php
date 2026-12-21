<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\Http\RateLimits;
use App\Models\User;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Accounts\Http\Requests\PhoneMoveRequest;
use App\Modules\Foundation\Http\Controllers\Web\SecurityController;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The phone move on the security pages (decision 38). The ticket lives in the encrypted session (the limiters'
 * ticket key); the page sees only the masked numbers and the request id, and posts the two codes. The two code
 * boxes stay open only while the move can still finish (B-N10).
 */
final class PhoneMoveController
{
    public function start(PhoneMoveRequest $request, string $surface, StartPhoneChange $start): RedirectResponse
    {
        $at = Surface::fromPrefix((string) $request->route('surface')) ?? abort(404);
        $started = $start->handle(self::user($request), $at, (string) $request->input('phone'), app()->getLocale());
        $request->session()->put(RateLimits::SESSION_TICKET, $started['ticket']);
        $request->session()->put(SecurityController::PHONE_CHANGE, ['id' => $started['requestId'], 'old' => $started['oldMasked'], 'new' => $started['newMasked']]);

        return back(303);
    }

    public function confirm(PhoneMoveRequest $request, string $change, ConfirmPhoneChange $confirm): RedirectResponse
    {
        $at = Surface::fromPrefix((string) $request->route('surface')) ?? abort(404);
        $ticket = RateLimits::currentTicket($request);
        $open = $request->session()->get(SecurityController::PHONE_CHANGE);
        if ($ticket === null || ! is_array($open) || ($open['id'] ?? null) !== $change) {
            // A session without a usable move is cleared. A move that IS open here belongs to another request than the
            // one posted (a late copy of an older confirm): it stays open (verifier round 4, R4-L2).
            if ($ticket === null || ! is_array($open)) {
                $request->session()->forget([RateLimits::SESSION_TICKET, SecurityController::PHONE_CHANGE]);
            }
            // R3-L3: a confirm that arrives again after this account's move finished (the session let go of it) gets
            // the answer of the first when it carries the same codes; otherwise it is told the step was already
            // completed, not that something is wrong with its ticket.
            $user = self::user($request);
            if ($confirm->repeatsFinished($user, $at, $change, (string) $request->input('old_code'), (string) $request->input('new_code'))) {
                return back(303);
            }
            throw $confirm->isCompleted($user, $change) ? CodeProblem::ticketUsed() : CodeProblem::ticketInvalid();
        }
        $device = $request->session()->get(SignInFlow::SESSION_DEVICE);
        try {
            $confirm->handle(self::user($request), $at, $ticket, $change, (string) $request->input('old_code'), (string) $request->input('new_code'),
                is_string($device) ? $device : null);
        } catch (CodeProblem|AuthProblem $refused) {
            // B-N10: a wrong code keeps the two boxes open (code_invalid). Any other refusal means this move can never
            // finish (a dead code or ticket, a taken number): it is closed and the page shows the start form again.
            if (! ($refused instanceof CodeProblem && $refused->problemCode === 'code_invalid')) {
                $confirm->close(self::user($request), $at, $ticket, $change, 'the move could not be finished');
                $request->session()->forget([RateLimits::SESSION_TICKET, SecurityController::PHONE_CHANGE]);
            }
            throw $refused;
        }
        $request->session()->forget([RateLimits::SESSION_TICKET, SecurityController::PHONE_CHANGE]);

        return back(303);
    }

    public function cancel(Request $request, StartPhoneChange $start): RedirectResponse
    {
        $open = $request->session()->get(SecurityController::PHONE_CHANGE);
        if (is_array($open) && is_string($open['id'] ?? null)) {
            $start->cancel(self::user($request), $open['id']);
        }
        $request->session()->forget([RateLimits::SESSION_TICKET, SecurityController::PHONE_CHANGE]);

        return back(303);
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
