<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Patient;

use App\Core\Http\ListQuery;
use App\Core\Ui\Words;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Payments\Actions\Checkout\QuoteCheckout;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Http\Requests\PayRequest;
use App\Modules\Payments\Http\Support\PaymentPages;
use App\Modules\Payments\Http\Support\WalletPages;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Support\FeeDifferencePurpose;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as Page;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What a person still owes (plan-WP-13 decision 31), and paying one of these amounts alone, on the same page as a booking. Whoever owes it
 * pays it from the wallet page too, also when they may not see the person any more: so the address of paying names the due alone, and
 * FeeDifferencePurpose asks who may.
 */
final class DuesController
{
    public function index(Request $request, PersonNames $names): Page
    {
        $person = BindPerson::person($request);
        $dues = ListQuery::from($request)->defaultSort('-created_at')->cursor(PatientDue::query()->where('person_id', $person->id)->where('status', 'open'))->through(WalletPages::due(...));
        $isForOther = in_array(BindPerson::basis($request), [PersonBasis::FamilyManager, PersonBasis::Caregiver], true);

        return AuthPages::render('patient/payments/dues', ['barName' => $isForOther ? $names->ofPerson($person->id) : null,
            'dues' => ['data' => $dues->data, 'meta' => $dues->meta], 'walletUrl' => WalletPages::WALLET]);
    }

    public function pay(Request $request, string $due, QuoteCheckout $quote, PaymentPages $pages, PersonAccess $access): Page|RedirectResponse
    {
        $row = self::row($due);
        $payer = AccountPages::user($request);
        $offer = $quote->handle($payer, FeeDifferencePurpose::TYPE, $row->id);
        // Paid, let go or taken off a refund, also behind the button "back".
        if (! $offer->facts->wanted) {
            return redirect()->route('app.wallet.show', status: 303);
        }

        return AuthPages::render('patient/payments/pay', $pages->pay($payer, $offer, $access->basis($payer, $row->person_id, Scope::Payments), $row->booking_id, $row->id));
    }

    public function store(PayRequest $request, string $due, StartPayment $start): Response
    {
        $started = $start->handle(AccountPages::user($request), FeeDifferencePurpose::TYPE, self::row($due)->id, $request->useWallet(), $request->totalTaka(), $request->instead());
        if ($started->address !== null) {
            return Inertia::location($started->address);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('payments.dues.paid')]);

        return redirect()->route('app.wallet.show', status: 303);
    }

    /** A pass that waits for its answer is paid where it is offered, never here. */
    public static function row(string $dueId): PatientDue
    {
        return PatientDue::query()->find($dueId) ?? throw new NotFoundHttpException;
    }
}
