<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Actions\Moves\ObjectToNumberMove;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Foundation\Http\AuthPages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * "This was not me" of a support number move (plan-WP-08 decision 37): the button of the notice on the patient website, and
 * the link in the SMS to the old number (component `website/number-move-object`): GET asks, POST (CSRF) objects. The token
 * is in the URL by design, and goes nowhere else than into the form's own POST address: `Referrer-Policy: no-referrer`
 * keeps it out of the address a next page or file is told it was opened from.
 */
final class NumberMoveObjectionController
{
    /** @throws AccountsProblem */
    public function object(Request $request, string $move, ObjectToNumberMove $objection): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $found = PhoneChangeRequest::query()->where('user_id', $user->id)->findOrFail(strtolower($move));
        Gate::authorize('object', $found);
        $objection->bySignedIn($user, $found);
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('accounts.phone_move.toast.objected')]);

        return redirect()->back(303, fallback: '/app');
    }

    public function show(Request $request, string $token, ObjectToNumberMove $objection): Response
    {
        return self::page($request, $objection, $objection->linkState($token), $token);
    }

    public function confirm(Request $request, string $token, ObjectToNumberMove $objection): Response
    {
        return self::page($request, $objection, $objection->byLink($token), $token);
    }

    private static function page(Request $request, ObjectToNumberMove $objection, string $state, string $token): Response
    {
        $page = AuthPages::render('website/number-move-object', [
            'state' => $state,
            'returns' => $objection->isWayBack($token, $state),
            'actions' => ['confirm' => $state === ObjectToNumberMove::CONFIRM ? '/phone-move/object/'.$token : null, 'home' => '/'],
        ])->toResponse($request);
        $page->headers->set('Referrer-Policy', 'no-referrer');

        return $page;
    }
}
