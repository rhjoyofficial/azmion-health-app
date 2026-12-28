<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Practice;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Gateway\PracticeGateway;
use App\Modules\Payments\Http\Requests\PressRequest;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\PayAddress;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The bank page of our own (plan-WP-13 decision 2). Only on a developer's computer or in a test, with sample mode on, asked at every
 * request; and only for the login that pays. It tells the "bank" what happened and makes us ask it, as the real one does: nothing is
 * settled here.
 */
final class PracticeBankController
{
    public function __construct(private readonly GatewayBinding $gateways) {}

    public function show(Request $request, string $payment): Response
    {
        [$row, $basket] = $this->find($request, $payment);

        return AuthPages::render('dev/practice-bank', [
            'totalTaka' => $row->amount_taka,
            'payBy' => $basket->expires_at->toIso8601ZuluString(),
            'buttons' => array_column(PracticeButton::cases(), 'value'),
            'pressUrl' => PayAddress::practiceBank($row->id),
            'backUrl' => PayAddress::wait($row->id),
        ]);
    }

    public function press(PressRequest $request, string $payment, PracticeGateway $bank): RedirectResponse
    {
        [$row, $basket] = $this->find($request, $payment);
        $bank->press($row->tran_id, $request->button(), $basket->expires_at);
        CheckPaymentJob::dispatch($row->id);

        return redirect(PayAddress::wait($row->id), 303);
    }

    /** @return array{Payment, Checkout} */
    private function find(Request $request, string $paymentId): array
    {
        $row = $this->gateways->practiceIsAllowed() ? Payment::query()->where('gateway', GatewayBinding::PRACTICE)->find($paymentId) : null;
        $basket = $row === null ? null : Checkout::query()->where('payer_user_id', AccountPages::user($request)->id)->find($row->checkout_id);
        if ($row === null || $basket === null) {
            throw new NotFoundHttpException;
        }

        return [$row, $basket];
    }
}
