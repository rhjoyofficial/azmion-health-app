<?php

declare(strict_types=1);

use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\BesideFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\PayFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * Paying beside a health worker (plan-WP-24 decision 26): only over the page of the bank. What the patient has stored is not offered and not
 * touched, the payment is the patient's own, and money that is on its way when the session ends buys the consult or goes back like any other.
 */

beforeEach(function (): void {
    $this->beside = BesideFixtures::open();
    $this->booking = $this->beside->booked();
    $this->pay = fn (array $data = []) => $this->beside->send("bookings/{$this->booking->id}/pay", ['use_wallet' => false, 'total' => BookingFixtures::FEE, ...$data]);
});

it('starts a payment of the patient at the bank, without a yes that was not given', function (): void {
    ($this->pay)()->assertStatus(409)->assertHeader('X-Inertia-Location');
    $basket = Checkout::query()->sole();

    expect([$basket->payer_user_id, $basket->person_id, $basket->wallet_used_taka])->toBe([$this->beside->patient->id, $this->beside->person->id, 0])
        ->and(DB::table('audit_logs')->where('action', 'payment.started')->sole())->actor_user_id->toBe($this->beside->worker->id)->actor_role->toBe('HW');
});

it('neither shows nor spends what the patient has stored', function (): void {
    PayFixtures::wallet($this->beside->patient->id, 300);
    $props = $this->beside->visit("bookings/{$this->booking->id}")->assertOk()->json('props');
    expect($props['pay']['lines'])->toBe([['kind' => 'doctor_service', 'taka' => BookingFixtures::FEE]])->and($props['pay']['toPayTaka'])->toBe(BookingFixtures::FEE)
        ->and((string) json_encode(array_intersect_key($props, array_flip(['booking', 'form', 'consent', 'pay']))))->not->toContain('allet')->not->toContain('oken');

    ($this->pay)(['use_wallet' => true, 'code' => 'WELCOME', 'token_taka' => 50])->assertHeader('X-Inertia-Location');
    expect(Checkout::query()->sole())->wallet_used_taka->toBe(0)->total_taka->toBe(BookingFixtures::FEE);
});

it('loses no money when the session ends while the patient pays', function (): void {
    ($this->pay)();
    $payment = Payment::query()->sole();
    PayFixtures::press($payment->id);
    $this->beside->over();

    expect(PayFixtures::check($payment->id)->status)->toBe('paid')
        ->and(Booking::query()->sole()->status)->toBe('confirmed')
        ->and($this->beside->visit("payments/{$payment->id}/wait")->status())->toBe(404);
    PeopleFixtures::web($this->beside->patient);
    PeopleFixtures::visit("/app/payments/{$payment->id}/wait")->assertOk();
});

it('sends money back to where it came from when it comes too late', function (): void {
    ($this->pay)();
    $payment = Payment::query()->sole();
    $this->beside->over();
    PayFixtures::runOut($this->beside->clock, $this->booking->refresh());
    DB::table('slots')->where('id', $this->beside->slot)->update(['status' => 'blocked']);
    PayFixtures::press($payment->id);

    expect(PayFixtures::check($payment->id))->status->toBe('paid')->late_after_hold->toBeTrue()
        ->and(DB::table('bookings')->where('id', $this->booking->id)->value('refund_reason') ?? DB::table('refunds')->value('reason_code'))->not->toBeNull();
});

it('starts nothing in a session that ended', function (): void {
    $this->beside->over();
    ($this->pay)()->assertNotFound();

    expect(Payment::query()->count())->toBe(0);
});

it('shows how the payment stands, by the session alone', function (): void {
    ($this->pay)();
    $payment = Payment::query()->sole();
    $page = $this->beside->visit("payments/{$payment->id}/wait")->assertOk()->json('props');

    expect((string) json_encode($page, JSON_UNESCAPED_SLASHES))->not->toContain('/app/')->and($page['stateUrl'])->toBe($this->beside->url("payments/{$payment->id}/state"));
    $this->beside->visit("payments/{$payment->id}/state")->assertOk()->assertJsonStructure(['status', 'ends']);
});

it('hides every payment that is not of a booking with help', function (): void {
    $own = PayFixtures::booked($this->beside->patient, $this->beside->person->id, BookingFixtures::slot($this->beside->doctor, '2027-01-18 09:00'));
    $started = PayFixtures::start($this->beside->patient, $own->id);

    $this->beside->visit("payments/{$started->paymentId}/wait")->assertNotFound();
    $this->beside->visit("payments/{$started->paymentId}/state")->assertNotFound();
});

it('leads whoever comes back from the bank to their own side', function (): void {
    ($this->pay)();
    $payment = Payment::query()->sole();

    $this->get("/payments/{$payment->id}/back")->assertRedirect($this->beside->url("payments/{$payment->id}/wait"));
    $this->beside->over();
    $this->get("/payments/{$payment->id}/back")->assertRedirect('/hw');
    test()->flushSession();
    PeopleFixtures::web($this->beside->patient);
    $this->get("/payments/{$payment->id}/back")->assertRedirect("/app/payments/{$payment->id}/wait");
    test()->flushSession();
    AccessFixtures::signIn($this->beside->worker, stepUp: false);
});
