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
use App\Modules\Foundation\Support\CodeProblem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The phone move on the security pages (decision 38). The ticket lives in the encrypted session (the limiters'
 * ticket key); the page sees only the masked numbers and the request id, and posts the two codes.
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
            $request->session()->forget([RateLimits::SESSION_TICKET, SecurityController::PHONE_CHANGE]);
            throw CodeProblem::ticketInvalid();
        }
        $device = $request->session()->get(SignInFlow::SESSION_DEVICE);
        $confirm->handle(self::user($request), $at, $ticket, $change, (string) $request->input('old_code'), (string) $request->input('new_code'),
            is_string($device) ? $device : null);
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
