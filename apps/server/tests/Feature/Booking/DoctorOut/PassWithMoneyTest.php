<?php

declare(strict_types=1);

use App\Modules\Booking\Actions\DoctorOut\AnswerPass;
use App\Modules\Booking\Jobs\PassOfferLapseJob;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\ShownConsent;
use App\Modules\DoctorPortal\Support\Intervention;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Contracts\PassMoney;
use App\Modules\Payments\Events\RefundDecided;
use App\Modules\Payments\Events\RefundDone;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\PassMoneyDesk;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\StartedPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorOutFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/*
 * A pass to another doctor with the real money behind it (plan-WP-19 decisions 16 and 17, plan-WP-13 decision 32): the consult and the taka
 * move together or not at all. The consult was sold for 500 taka: 400 for the first doctor, 100 for us. At the practice bank.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Event::fake([RefundDecided::class, RefundDone::class]);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->login = DoctorOutFixtures::login($this->doctor);
    DoctorOutFixtures::works($this->doctor);
    $this->slot = BookingFixtures::slot($this->doctor, DoctorOutFixtures::AT);
    $this->booking = Pay::booked($this->user, $this->person->id, $this->slot);
    Pay::paid($this->user, $this->booking->id);
    /** The doctor gives the patient to a colleague who takes so much. */
    $this->pass = function (int $taka): Intervention {
        $this->other = DoctorOutFixtures::colleague($this->doctor, $taka);
        $offer = DoctorOutFixtures::pass($this->login, $this->booking->refresh(), $this->other, $taka);
        Pay::commitChecks();
        $this->clock->advance('1 minute');
        app()->forgetScopedInstances();

        return $offer;
    };
    $this->consent = new ShownConsent((int) DB::table('consent_documents')->where('key', 'consult_consent')->where('locale', 'en')->where('status', 'published')->value('version'), 'en');
    $this->payNow = fn (Intervention $offer, int $shown): StartedPayment => tap(
        app(AnswerPass::class)->payNow($this->user, $this->person->id, $this->booking->id, $offer->id, $this->consent, false, $shown), static fn () => Pay::commitChecks());
    $this->payLater = function (Intervention $offer): void {
        app(AnswerPass::class)->payLater($this->user, $this->person->id, $this->booking->id, $offer->id, $this->consent);
        Pay::commitChecks();
    };
    $this->arrives = function (StartedPayment $started): void {
        Pay::press((string) $started->paymentId);
        Pay::check((string) $started->paymentId);
    };
    /** [with the other doctor, at their time, fee, decision, settlement] */
    $this->state = function (): array {
        $row = DB::table('bookings')->where('id', $this->booking->id)->sole();
        $pass = DB::table('booking_interventions')->where('booking_id', $this->booking->id)->sole();

        return [$row->doctor_id === $this->other, $row->slot_id === DoctorOutFixtures::slotOf($this->other), (int) $row->fee_taka, $pass->patient_decision, $pass->settlement];
    };
    /** [with the other doctor, share, ended] of each share, oldest first. */
    $this->shares = fn (): array => DoctorEarning::query()->where('booking_id', $this->booking->id)->orderBy('id')->get()
        ->map(fn (DoctorEarning $one): array => [$one->doctor_id === $this->other, $one->share_taka, $one->ended_at !== null])->all();
});

afterEach(function (): void {
    Pay::commitChecks();
});

const WP19B_SOLD = [1100 => 500, 2100 => 400, 4110 => 100];

it('has the money of the payments behind it', function (): void {
    expect(app(PassMoney::class))->toBeInstanceOf(PassMoneyDesk::class);
});

it('gives the difference back and the new share to the new doctor, in the tap of the doctor', function (int $taka, ?string $how, array $books, int $share): void {
    ($this->pass)($taka);

    expect(($this->state)())->toBe([true, true, $taka, 'not_needed', $how])->and(Pay::balances())->toBe($books)
        ->and(($this->shares)())->toBe([[false, 400, true], [true, $share, false]]);
})->with([
    'cheaper' => [300, 'wallet_credit', [1100 => 500, 2100 => 240, 2200 => 200, 4110 => 60], 240],
    'the same price' => [500, null, WP19B_SOLD, 400],
]);

it('moves consult and money at once when the patient keeps the difference open', function (): void {
    $offer = ($this->pass)(700);
    expect(($this->state)())->toBe([false, false, 500, 'pending', null])->and(Pay::balances())->toBe(WP19B_SOLD);

    ($this->payLater)($offer);

    expect(($this->state)())->toBe([true, true, 700, 'accepted', 'due'])->and(PatientDue::query()->sole()->owed_taka)->toBe(200)
        ->and(Pay::balances())->toBe([1100 => 500, 1200 => 200, 2100 => 560, 4110 => 140])->and(($this->shares)())->toBe([[false, 400, true], [true, 560, false]]);
});

it('takes the yes back with everything when no more may be owed', function (): void {
    $offer = ($this->pass)(700);
    Pay::set('dues.max_open_taka', 199);

    expect(Pay::problem(fn () => ($this->payLater)($offer))->problem)->toBe('due_not_allowed')
        ->and(($this->state)())->toBe([false, false, 500, 'pending', null])->and(Pay::balances())->toBe(WP19B_SOLD)
        ->and(CalendarFixtures::state(DoctorOutFixtures::slotOf($this->other))[0])->toBe('held');
});

it('moves the consult when the money has arrived, and not before', function (): void {
    $started = ($this->payNow)(($this->pass)(700), 200);
    expect(($this->state)())->toBe([false, false, 500, 'pending', null]);

    ($this->arrives)($started);

    expect(($this->state)())->toBe([true, true, 700, 'accepted', 'paid_now'])->and(Pay::balances())->toBe([1100 => 700, 2100 => 560, 4110 => 140])
        ->and(CalendarFixtures::state(DoctorOutFixtures::slotOf($this->other))[0])->toBe('booked');
});

it('sends money back that comes after the end of the offer; the first consult stands', function (string $end): void {
    $offer = ($this->pass)(700);
    $started = ($this->payNow)($offer, 200);
    if ($end === 'no') {
        app(AnswerPass::class)->decline($this->user, $this->person->id, $this->booking->id, $offer->id);
    } else {
        $this->clock->advance('2 hours');
        app(AnswerPass::class)->lapse($offer->id);
    }
    Pay::commitChecks();
    ($this->arrives)($started);

    expect(($this->state)())->toBe([false, false, 500, $end === 'no' ? 'declined' : 'lapsed', null])
        ->and(array_map(static fn (array $one): array => [$one[1], $one[2]], Pay::refunds()))->toBe([['approved', 200]])
        ->and(Pay::balances())->toBe([1100 => 700, 2100 => 400, 2210 => 200, 4110 => 100])->and(($this->shares)())->toBe([[false, 400, false]]);
})->with(['no', 'nobody answered']);

it('takes no money for a doctor who has come to the side of the patient, and sends back what was on its way', function (bool $isAtBank): void {
    $offer = ($this->pass)(700);
    $started = $isAtBank ? ($this->payNow)($offer, 200) : null;
    $payments = Payment::query()->count();
    DoctorOutFixtures::isAlso($this->other, BookingFixtures::caregiver($this->person, ['bookings']));
    app()->forgetScopedInstances();

    if ($started !== null) {
        ($this->arrives)($started);
    } else {
        expect(fn () => ($this->payNow)($offer, 200))->toThrow(fn (BookingProblem $no) => expect($no->problem)->toBe('offer_over'));
    }

    expect(array_slice(($this->state)(), 0, 3))->toBe([false, false, 500])->and(Payment::query()->count())->toBe($payments)
        ->and(array_map(static fn (array $one): array => [$one[1], $one[2]], Pay::refunds()))->toBe($isAtBank ? [['approved', 200]] : [])
        ->and(Pay::balances())->toBe($isAtBank ? [1100 => 700, 2100 => 400, 2210 => 200, 4110 => 100] : WP19B_SOLD)->and(($this->shares)())->toBe([[false, 400, false]]);
})->with(['before the bank page' => false, 'at the bank' => true]);

it('ends cleanly when the care is given to the new doctor between the offer and the confirmed payment: the patient chooses again and sees no error', function (): void {
    $started = ($this->payNow)(($this->pass)(700), 200);
    DoctorOutFixtures::isAlso($this->other, BookingFixtures::caregiver($this->person, ['bookings']));
    ($this->arrives)($started);
    // The bank tells it twice.
    Pay::check((string) $started->paymentId);
    app()->forgetScopedInstances();
    app()->call([new PassOfferLapseJob, 'handle']);
    Pay::commitChecks();

    expect(($this->state)())->toBe([false, false, 500, 'lapsed', null])->and(array_map(static fn (array $one): array => [$one[1], $one[2]], Pay::refunds()))->toBe([['approved', 200]])
        ->and(CalendarFixtures::state(DoctorOutFixtures::slotOf($this->other))[0])->toBe('open')->and(($this->shares)())->toBe([[false, 400, false]]);

    OfficeFixtures::signIn($this->user, Surface::PatientWeb);
    $url = "/app/people/{$this->person->id}/bookings/{$this->booking->id}";
    $page = OfficeFixtures::props($url);
    expect($page['doctorCannotCome'])->toBeTrue()->and($page['own']['cancel']['shareBp'])->toBe(10000);
    OfficeFixtures::visit("{$url}/new-doctor")->assertRedirect($url);
    OfficeFixtures::visit('/app/payments/'.Payment::query()->findOrFail($started->paymentId)->checkout_id)->assertOk();
});

it('gives back all that was paid, the difference too, when the patient does not want the new doctor after all', function (): void {
    ($this->arrives)(($this->payNow)(($this->pass)(700), 200));
    // One day before the start only a part would come back; the doctor chose this, so all of it does.
    $this->clock->set('2027-01-18 02:00:00');
    MyBookingFixtures::cancel($this->user, $this->booking->id, 10000);
    app()->forgetScopedInstances();
    app(SettleBookingDebts::class)->handle($this->booking->id);

    expect(array_sum(array_column(Pay::refunds(), 2)))->toBe(700);
});

it('makes no offer for a consult whose share is paid out already: nothing is held and nobody is asked', function (): void {
    DB::table('doctor_earnings')->where('booking_id', $this->booking->id)->update(['released_at' => $this->clock->now(),
        'released_entry_id' => app(Postings::class)->earningsReleased(DoctorEarning::query()->sole()->id, $this->doctor, 400)]);

    expect(Pay::problem(fn () => ($this->pass)(700))->problem)->toBe('share_released')
        ->and(DB::table('booking_interventions')->count())->toBe(0)->and(CalendarFixtures::state(DoctorOutFixtures::slotOf($this->other))[0])->toBe('open');
});
