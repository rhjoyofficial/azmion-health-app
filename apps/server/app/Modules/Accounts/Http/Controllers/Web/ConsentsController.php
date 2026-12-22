<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Modules\Accounts\Actions\Consent\SetAiListening;
use App\Modules\Accounts\Actions\Consent\WithdrawConsent;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\AiListeningRequest;
use App\Modules\Accounts\Http\Requests\WithdrawConsentRequest;
use App\Modules\Accounts\Support\AccountPages;
use Illuminate\Http\RedirectResponse;

/** The consents of a person on the patient website (plan-WP-08 decisions 24, 28 and 50). Thin: each route is one Action. */
final class ConsentsController
{
    /** The AI listening switch (decision 24, CR-07): no step-up either way. */
    public function aiListening(AiListeningRequest $request, SetAiListening $set): RedirectResponse
    {
        $set->handle(AccountPages::user($request), BindPerson::person($request)->id, $request->enabled());

        return back(303);
    }

    public function withdraw(WithdrawConsentRequest $request, WithdrawConsent $withdraw): RedirectResponse
    {
        $user = AccountPages::user($request);
        $person = BindPerson::person($request);
        $withdraw->handle($user, $person->id, $request->key());

        // The own required tick is withdrawn: the re-consent page is the one page left (decision 24).
        return $request->key() === 'signup_required' && $person->user_id === $user->id ? redirect('/app/consent/renew', 303) : back(303);
    }
}
