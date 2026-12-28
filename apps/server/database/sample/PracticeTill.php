<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\GiveConsultConsent;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Actions\Checkout\SettlePayment;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Gateway\PracticeGateway;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\GatewayDoor;
use RuntimeException;

/**
 * Pays a sample booking the way a patient does (plan-WP-13, "Sample data"): the yes to the consult, the press on "pay", a button on the
 * page of our practice bank, and our own question to that bank. No money moves, and no row of the money is written here.
 */
final class PracticeTill
{
    public function __construct(
        private readonly GatewayDoor $door,
        private readonly GiveBookingConsent $consent,
        private readonly GiveConsultConsent $texts,
        private readonly StartPayment $start,
        private readonly PracticeGateway $bank,
        private readonly SettlePayment $settle,
    ) {}

    /** Only the practice bank is paid here. With another one, or none, the samples stand without money. */
    public function isOpen(): bool
    {
        return $this->door->gateway() instanceof PracticeGateway;
    }

    public function pay(User $payer, Booking $booking, PracticeButton $button = PracticeButton::Paid): Payment
    {
        $version = $this->texts->text('bn')->version ?? throw new RuntimeException('The sample payments need the consent text: db:seed must run first.');
        $this->consent->handle($payer, $booking->person_id, $booking->id, $version, 'bn');
        $started = $this->start->handle($payer, 'booking', $booking->id, useWallet: false, shownTaka: $booking->fee_taka);
        $payment = Payment::query()->findOrFail($started->paymentId);
        $this->bank->press($payment->tran_id, $button);
        $this->settle->handle($payment->id, $this->bank->ask($payment->tran_id));

        return $payment->refresh();
    }
}
