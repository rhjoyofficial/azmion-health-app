<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Practice;

use App\Models\User;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Support\BookingPurpose;
use App\Modules\Booking\Support\HelpSessions;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Gateway\PracticeGateway;
use App\Modules\Payments\Http\Requests\PressRequest;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\WayBack;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The bank page of our own (plan-WP-13 decision 2). Only on a developer's computer or in a test, with sample mode on, asked at every
 * request; and only for the login that pays, or for the health worker beside it whose session is open. It tells the "bank" what happened and makes us ask it, as the real one does: nothing is
 * settled here.
 */
final class PracticeBankController
{
    public function __construct(private readonly GatewayBinding $gateways, private readonly HelpSessions $sessions, private readonly WayBack $back) {}

    public function show(Request $request, string $payment): Response
    {
        [$row, $basket] = $this->find($request, $payment);

        return AuthPages::render('dev/practice-bank', [
            'totalTaka' => $row->amount_taka,
            'payBy' => $basket->expires_at->toIso8601ZuluString(),
            'buttons' => array_column(PracticeButton::cases(), 'value'),
            'pressUrl' => '/'.$request->path(),
            'backUrl' => $this->back->of($row),
        ]);
    }

    public function press(PressRequest $request, string $payment, PracticeGateway $bank): RedirectResponse
    {
        [$row, $basket] = $this->find($request, $payment);
        $bank->press($row->tran_id, $request->button(), $basket->expires_at);
        CheckPaymentJob::dispatch($row->id);

        return redirect($this->back->of($row), 303);
    }

    /** @return array{Payment, Checkout} */
    private function find(Request $request, string $paymentId): array
    {
        $row = $this->gateways->practiceIsAllowed() ? Payment::query()->where('gateway', GatewayBinding::PRACTICE)->find($paymentId) : null;
        $basket = $row === null ? null : Checkout::query()->find($row->checkout_id);
        if ($row === null || $basket === null || ! $this->mayPress(AccountPages::user($request), $basket)) {
            throw new NotFoundHttpException;
        }

        return [$row, $basket];
    }

    private function mayPress(User $user, Checkout $basket): bool
    {
        return $basket->payer_user_id === $user->id
            || ($user->account_kind === 'staff' && $basket->purpose_type === BookingPurpose::TYPE && $this->sessions->idFor($user, $basket->person_id) !== null);
    }
}
