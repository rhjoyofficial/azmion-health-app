<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Support\BookingPurpose;
use App\Modules\Booking\Support\HelpSessions;
use App\Modules\Booking\Support\OpenHelp;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Actions\Checkout\WatchPayment;
use App\Modules\Payments\Http\Requests\PayRequest;
use App\Modules\Payments\Http\Support\PaymentPages;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\PayAddress;
use App\Modules\Payments\Support\PaymentEnd;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as Page;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Paying beside a health worker (plan-WP-24 decision 26): the payment is the patient's own and goes over the page of the bank alone. What the
 * patient has stored (wallet, tokens, a code) has no way in here, whatever the browser sends. When the session ends in between, the money
 * settles as every other payment does; only this page of the worker is shut.
 */
final readonly class PayBesideController
{
    public function __construct(private HelpSessions $sessions) {}

    public function store(PayRequest $request, string $session, string $booking, StartPayment $start): Response
    {
        $help = $this->help($request, $session);
        $row = $this->sessions->booking($help, $booking);
        $started = $start->handle($help->login, BookingPurpose::TYPE, $row->id, false, $request->totalTaka(), $request->instead());

        // The bank page of our own, on a developer's computer, has a twin for the worker.
        $address = $started->paymentId !== null && $started->address === PayAddress::practiceBank($started->paymentId) ? "/hw{$started->address}" : $started->address;

        return $address !== null ? Inertia::location($address) : redirect(PublicUrl::to($help->at("bookings/{$row->id}")), 303);
    }

    /** Whoever comes back from the page of the bank (WayBack): the patient to their own page, the worker to that of their open session. */
    public function back(Request $request, string $payment): RedirectResponse
    {
        $user = AccountPages::user($request);
        if ($user->account_kind !== 'staff') {
            return redirect(PublicUrl::to(PayAddress::wait($payment)), 303);
        }
        $basket = Payment::query()->find($payment)?->checkout;
        $sessionId = $basket?->purpose_type === BookingPurpose::TYPE ? $this->sessions->idFor($user, $basket->person_id) : null;

        return redirect(PublicUrl::to($sessionId === null ? '/hw' : "/hw/sessions/{$sessionId}/payments/{$payment}/wait"), 303);
    }

    public function wait(Request $request, string $session, string $payment, WatchPayment $watch): Page
    {
        $help = $this->help($request, $session);
        $row = $this->payment($help, $payment, $watch);
        // A time that ran out while the patient paid is no booking to go on with: back to the start of the session.
        $isStill = $this->sessions->bookings($help)->whereKey($row->checkout->purpose_id)->exists();
        $booking = $help->at($isStill ? "bookings/{$row->checkout->purpose_id}" : '');

        return AuthPages::render('admin/hw/wait', [
            'state' => PaymentPages::state($row), 'stateUrl' => $help->at("payments/{$row->id}/state"), 'bookingUrl' => $booking, 'isOrder' => false, 'isChat' => false,
            'payAgainUrl' => in_array(PaymentEnd::of($row), ['failed', 'over', 'wrong_sum'], true) && $isStill ? $booking : null, 'paymentUrl' => $booking,
        ]);
    }

    public function state(Request $request, string $session, string $payment, WatchPayment $watch): JsonResponse
    {
        return new JsonResponse(PaymentPages::state($this->payment($this->help($request, $session), $payment, $watch)), headers: ['Cache-Control' => 'no-store, private']);
    }

    /** A payment of a booking of this session; any other one of the patient does not exist here. */
    private function payment(OpenHelp $help, string $paymentId, WatchPayment $watch): Payment
    {
        $payment = $watch->handle($help->login, strtolower($paymentId));
        $isHelped = $payment->checkout->purpose_type === BookingPurpose::TYPE && $this->sessions->hasHelped($help, $payment->checkout->purpose_id);

        return $isHelped ? $payment : throw new NotFoundHttpException;
    }

    private function help(Request $request, string $session): OpenHelp
    {
        return $this->sessions->open(AccountPages::user($request), $session);
    }
}
