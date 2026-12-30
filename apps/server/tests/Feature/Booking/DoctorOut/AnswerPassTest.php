<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\GiveConsultConsent;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\Booking\MoveBooking;
use App\Modules\Booking\Actions\DoctorOut\AgreeToNewTime;
use App\Modules\Booking\Actions\DoctorOut\AnswerPass;
use App\Modules\Booking\Jobs\PassOfferLapseJob;
use App\Modules\Booking\Jobs\TellPatientsDoctorIsOutJob;
use App\Modules\Booking\Policies\BookingPolicy;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Booking\Support\ConsentHolds;
use App\Modules\Booking\Support\ShownConsent;
use App\Modules\DoctorPortal\Support\Intervention;
use App\Modules\Payments\Contracts\PassDeals;
use App\Modules\Payments\Support\PaymentProblem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorOutFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PassMoneyStandIn;

uses(RefreshDatabase::class);

/*
 * The patient's side of a doctor's emergency (plan-WP-19 decisions 16 to 18): yes and pay now, yes and pay later, no, no answer at all,
 * and "the new time fits me". Whoever does not want what the doctor chose gets everything back until the start.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    Queue::fake();
    $this->money = PassMoneyStandIn::bind();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->office = AccessFixtures::staff();
    $this->doctor = CalendarFixtures::doctor();
    $this->login = DoctorOutFixtures::login($this->doctor);
    DoctorOutFixtures::works($this->doctor);
    $this->slot = BookingFixtures::slot($this->doctor, DoctorOutFixtures::AT);
    $this->booking = MyBookingFixtures::paid($this->user, $this->person->id, $this->slot);
    $this->other = DoctorOutFixtures::colleague($this->doctor, 800);
    $this->offered = DoctorOutFixtures::slotOf($this->other);
    $this->consent = new ShownConsent((int) DB::table('consent_documents')->where('key', 'consult_consent')->where('locale', 'en')->where('status', 'published')->value('version'), 'en');
    $this->now = fn (): array => (array) DB::table('bookings')->where('id', $this->booking->id)->sole(['status', 'doctor_id', 'slot_id', 'fee_taka']);
    $this->decision = fn (): string => (string) DB::table('booking_interventions')->value('patient_decision');
    $this->withOther = ['status' => 'confirmed', 'doctor_id' => $this->other, 'slot_id' => $this->offered, 'fee_taka' => 800];
    $this->asBefore = ['status' => 'confirmed', 'doctor_id' => $this->doctor, 'slot_id' => $this->slot, 'fee_taka' => 500];
});

function wp19b_offer(): Intervention
{
    $offer = DoctorOutFixtures::pass(test()->login, test()->booking, test()->other, 800);
    test()->clock->advance('1 minute');
    app()->forgetScopedInstances();

    return $offer;
}

function wp19b_answer(): AnswerPass
{
    app()->forgetScopedInstances();

    return app(AnswerPass::class);
}

/** The doctor of the offer has a second login as a patient, with the same number, and now takes care of this person. */
function wp19b_careIsGiven(): void
{
    DoctorOutFixtures::isAlso(test()->other, BookingFixtures::caregiver(test()->person, ['bookings']));
    app()->forgetScopedInstances();
}

function wp19b_word(Closure $act): string
{
    app()->forgetScopedInstances();
    try {
        $act();
    } catch (BookingProblem|PaymentProblem $no) {
        return $no->problem;
    } catch (NotFoundHttpException) {
        return '404';
    }

    return 'went through';
}

it('yes, and the difference later: the booking stands with the new doctor, and the first one is told', function (): void {
    $offer = wp19b_offer();
    wp19b_answer()->payLater($this->user, $this->person->id, $this->booking->id, $offer->id, $this->consent);

    expect(($this->now)())->toBe($this->withOther)->and(($this->decision)())->toBe('accepted')
        ->and($this->money->calls)->toBe(["settle {$offer->id}"])
        ->and(CalendarFixtures::state($this->slot)[0])->toBe('void')->and(CalendarFixtures::state($this->offered)[0])->toBe('booked')
        ->and(app(ConsentHolds::class)->for($this->booking->refresh()))->toBeTrue()
        ->and(AccessFixtures::notices($this->login, BookingNotices::FOR_DOCTOR_GIVEN_AWAY))->toBe(1)
        ->and(AccessFixtures::notices(DoctorOutFixtures::login($this->other), BookingNotices::FOR_DOCTOR_NEW))->toBe(1);

    // The second tap changes nothing and is no error.
    wp19b_answer()->payLater($this->user, $this->person->id, $this->booking->id, $offer->id, $this->consent);
    expect($this->money->calls)->toBe(["settle {$offer->id}"]);
});

it('yes, and pay now: nothing moves until the money is there, and then it moves once', function (): void {
    $offer = wp19b_offer();
    $started = wp19b_answer()->payNow($this->user, $this->person->id, $this->booking->id, $offer->id, $this->consent, false, 300);
    expect($started->isPaid())->toBeFalse()->and(($this->now)())->toBe($this->asBefore)->and(($this->decision)())->toBe('pending');

    expect($this->money->payArrives($offer->id))->toBeTrue()->and(($this->now)())->toBe($this->withOther)->and(($this->decision)())->toBe('accepted')
        ->and($this->money->payArrives($offer->id))->toBeFalse();
});

it('yes, and the wallet pays it all: it moves at once', function (): void {
    $this->money->walletPaysAll = true;
    $offer = wp19b_offer();

    expect(wp19b_answer()->payNow($this->user, $this->person->id, $this->booking->id, $offer->id, $this->consent, true, 0)->isPaid())->toBeTrue()
        ->and(($this->now)())->toBe($this->withOther);
});

it('the money comes too late: nothing moves', function (Closure $meanwhile): void {
    $offer = wp19b_offer();
    wp19b_answer()->payNow($this->user, $this->person->id, $this->booking->id, $offer->id, $this->consent, false, 300);
    $meanwhile($offer);
    $before = ($this->now)();

    expect($this->money->payArrives($offer->id))->toBeFalse()->and(($this->now)())->toBe($before)->and(CalendarFixtures::state($this->offered)[0])->not->toBe('booked');
})->with([
    'the time is over, the job has not run' => [fn () => test()->clock->advance('30 minutes')],
    'the time is over, the job has run' => [function (): void {
        test()->clock->advance('30 minutes');
        app()->call([new PassOfferLapseJob, 'handle']);
    }],
    'they said no' => [fn (Intervention $offer) => wp19b_answer()->decline(test()->user, test()->person->id, test()->booking->id, $offer->id)],
    'the doctor cancelled' => [fn () => DoctorOutFixtures::cancel(test()->login, test()->booking)],
]);

/** Runs every look that was asked for, as the worker does. @return array{int, int} how often the patient and the office heard "your doctor cannot come" */
function wp19b_told(): array
{
    foreach (Queue::pushed(TellPatientsDoctorIsOutJob::class) as $look) {
        app()->forgetScopedInstances();
        app()->call([$look, 'handle']);
    }

    return [AccessFixtures::notices(test()->user, BookingNotices::DOCTOR_CANNOT_COME), AccessFixtures::notices(test()->office, BookingNotices::FOR_OFFICE_DOCTOR_OUT)];
}

it('tells the patient once that they choose again, though the pass and the end of the offer each ask for a look', function (bool $isFirstLookLate): void {
    $offer = wp19b_offer();
    expect(Queue::pushed(TellPatientsDoctorIsOutJob::class))->toHaveCount(1);
    if (! $isFirstLookLate) {
        // While another doctor is offered nobody hears "choose another time".
        expect(wp19b_told())->toBe([0, 0])->and($this->booking->refresh()->doctor_out_since)->toBeNull();
    }
    wp19b_answer()->decline($this->user, $this->person->id, $this->booking->id, $offer->id);

    expect(Queue::pushed(TellPatientsDoctorIsOutJob::class))->toHaveCount(2)->and(wp19b_told())->toBe([1, 1]);
    // Both looks once more, and the one of every five minutes.
    $this->clock->advance('5 minutes');
    expect(wp19b_told())->toBe([1, 1]);
    app()->call([new TellPatientsDoctorIsOutJob, 'handle']);
    expect(wp19b_told())->toBe([1, 1])->and(AccessFixtures::audits('booking.doctor_out'))->toHaveCount(1);
})->with(['the first look runs at once' => false, 'the first look runs after the offer has ended' => true]);

it('gives nobody to a doctor who has come to their side since the offer: no yes counts, no bank page opens, and the offer is over', function (string $how): void {
    $offer = wp19b_offer();
    wp19b_careIsGiven();
    $yes = $how === 'later' ? fn () => app(AnswerPass::class)->payLater($this->user, $this->person->id, $this->booking->id, $offer->id, $this->consent)
        : fn () => app(AnswerPass::class)->payNow($this->user, $this->person->id, $this->booking->id, $offer->id, $this->consent, false, 300);

    // The word that every offer has when its time is over: it says nothing of who cares for whom.
    expect(wp19b_word($yes))->toBe('offer_over')->and(($this->now)())->toBe($this->asBefore)->and(($this->decision)())->toBe('lapsed')
        ->and(CalendarFixtures::state($this->offered)[0])->toBe('open')->and($this->money->calls)->toBe(["lapse {$offer->id}"])
        ->and(AccessFixtures::notices(DoctorOutFixtures::login($this->other), BookingNotices::FOR_DOCTOR_NEW))->toBe(0);
    expect(wp19b_told())->toBe([1, 1]);
})->with(['now', 'later']);

it('ends such an offer within the minute, also when nobody answers or the money is on its way, and leaves the others open', function (bool $isAtBank): void {
    $offer = wp19b_offer();
    if ($isAtBank) {
        wp19b_answer()->payNow($this->user, $this->person->id, $this->booking->id, $offer->id, $this->consent, false, 300);
    }
    app()->call([new PassOfferLapseJob, 'handle']);
    expect(($this->decision)())->toBe('pending');

    wp19b_careIsGiven();
    if ($isAtBank) {
        expect($this->money->payArrives($offer->id))->toBeFalse();
    }
    app()->forgetScopedInstances();
    app()->call([new PassOfferLapseJob, 'handle']);

    expect(($this->decision)())->toBe('lapsed')->and(($this->now)())->toBe($this->asBefore)->and(CalendarFixtures::state($this->offered)[0])->toBe('open');
    expect(wp19b_told())->toBe([1, 1]);
})->with(['nobody answers' => false, 'the money is on its way' => true]);

it('asks for the yes to the consult in the same step, and says so', function (): void {
    $offer = wp19b_offer();

    expect(wp19b_word(fn () => app(AnswerPass::class)->payLater($this->user, $this->person->id, $this->booking->id, $offer->id, null)))->toBe('consult_consent_due')
        ->and(wp19b_word(fn () => app(AnswerPass::class)->payNow($this->user, $this->person->id, $this->booking->id, $offer->id, null, false, 300)))->toBe('consult_consent_due')
        ->and(($this->now)())->toBe($this->asBefore);
});

it('takes everything back when the due is not allowed', function (): void {
    $this->money->dueAllowed = false;
    $offer = wp19b_offer();

    expect(wp19b_word(fn () => app(AnswerPass::class)->payLater($this->user, $this->person->id, $this->booking->id, $offer->id, $this->consent)))->toBe('due_not_allowed')
        ->and(($this->now)())->toBe($this->asBefore)->and(($this->decision)())->toBe('pending');
});

it('no, or no answer: the held time is free, and the patient is asked to choose another time or take the money', function (string $how): void {
    $offer = wp19b_offer();
    if ($how === 'declined') {
        wp19b_answer()->decline($this->user, $this->person->id, $this->booking->id, $offer->id);
        wp19b_answer()->decline($this->user, $this->person->id, $this->booking->id, $offer->id);
    } else {
        app()->call([new PassOfferLapseJob, 'handle']);
        expect(($this->decision)())->toBe('pending');
        $this->clock->advance('29 minutes');
        app()->call([new PassOfferLapseJob, 'handle']);
        app()->call([new PassOfferLapseJob, 'handle']);
    }

    expect(($this->decision)())->toBe($how)->and(CalendarFixtures::state($this->offered)[0])->toBe('open')->and(($this->now)())->toBe($this->asBefore)
        ->and($this->money->calls)->toBe(["lapse {$offer->id}"]);
    Queue::assertPushed(TellPatientsDoctorIsOutJob::class);
    app()->forgetScopedInstances();
    app()->call([new TellPatientsDoctorIsOutJob([$this->slot]), 'handle']);
    expect(AccessFixtures::notices($this->user, BookingNotices::DOCTOR_CANNOT_COME))->toBe(1)
        ->and(wp19b_word(fn () => app(AnswerPass::class)->payLater($this->user, $this->person->id, $this->booking->id, $offer->id, $this->consent)))->toBe('offer_over');
})->with(['declined', 'lapsed']);

it('leaves alone a time that was let go and is held for somebody else by now', function (): void {
    wp19b_offer();
    $this->clock->advance('40 minutes');
    DB::table('slots')->where('id', $this->offered)->update(['hold_expires_at' => '2027-01-15 07:00+00']);
    app()->call([new PassOfferLapseJob, 'handle']);

    expect(($this->decision)())->toBe('lapsed')->and(CalendarFixtures::state($this->offered)[0])->toBe('held');
});

it('ends the offer when the patient cancels or moves, and gives everything back', function (string $how): void {
    $offer = wp19b_offer();
    app()->forgetScopedInstances();
    if ($how === 'cancel') {
        MyBookingFixtures::cancel($this->user, $this->booking->id, 10000);
        expect($this->booking->refresh()->refund_bp)->toBe(10000);
    } else {
        $new = DoctorOutFixtures::time($this->doctor, '2027-01-20 09:00');
        app(MoveBooking::class)->handle($this->user, $this->person->id, $this->booking->id, $new, MyBookingFixtures::version($this->booking->id));
        expect($this->booking->refresh()->slot_id)->toBe($new);
    }

    expect(($this->decision)())->toBe('declined')->and(CalendarFixtures::state($this->offered)[0])->toBe('open')->and($this->money->calls)->toBe(["lapse {$offer->id}"]);
})->with(['cancel', 'move']);

it('is answered by whoever may book and pay for the person, and by nobody else', function (array $scopes, bool $mayPay, bool $mayDecline): void {
    $offer = wp19b_offer();
    $caregiver = BookingFixtures::caregiver($this->person, $scopes);
    expect(app(PassDeals::class)->mayDecide($caregiver, $offer->id))->toBe($mayPay)
        ->and(wp19b_word(fn () => app(AnswerPass::class)->payLater($caregiver, $this->person->id, $this->booking->id, $offer->id, $this->consent)) !== '404')->toBe($mayPay);
    if (! $mayPay) {
        expect(wp19b_word(fn () => app(AnswerPass::class)->decline($caregiver, $this->person->id, $this->booking->id, $offer->id)) !== '404')->toBe($mayDecline);
    }
})->with([
    'books and pays' => [['bookings', 'payments'], true, true], 'books' => [['bookings'], false, true], 'pays' => [['payments'], false, false],
]);

it('knows no offer of another booking, of a stranger, or an unknown one', function (): void {
    $offer = wp19b_offer();
    [$stranger, $person] = BookingFixtures::signedUp();
    $second = MyBookingFixtures::paid($this->user, $this->person->id, DoctorOutFixtures::time($this->doctor, '2027-01-21 09:00'));
    $answer = fn (User $as, string $personId, string $bookingId, string $offerId): string => wp19b_word(fn () => app(AnswerPass::class)->decline($as, $personId, $bookingId, $offerId));

    expect($answer($stranger, $this->person->id, $this->booking->id, $offer->id))->toBe('404')
        ->and($answer($stranger, $person->id, $this->booking->id, $offer->id))->toBe('404')
        ->and($answer($this->user, $this->person->id, $second->id, $offer->id))->toBe('404')
        ->and($answer($this->user, $this->person->id, $this->booking->id, (string) Str::uuid7()))->toBe('404')
        ->and(app(PassDeals::class)->mayDecide($stranger, $offer->id))->toBeFalse()
        ->and(app(PassDeals::class)->find((string) Str::uuid7()))->toBeNull();
});

it('lets the new doctor read nothing before the patient has said yes to them', function (): void {
    $cheaper = DoctorOutFixtures::colleague($this->doctor, 400);
    // The yes to the first doctor is there.
    $consult = (string) DB::table('consults')->where('booking_id', $this->booking->id)->value('id');
    app(GiveConsultConsent::class)->handle($this->user, $this->person->id, $consult, $this->consent->version, 'en');
    $this->clock->advance('1 minute');
    DoctorOutFixtures::pass($this->login, $this->booking, $cheaper, 400);
    $this->clock->advance('2 days 20 hours 40 minutes');
    $new = DoctorOutFixtures::login($cheaper);
    $mayRead = function () use ($new): bool {
        app()->forgetScopedInstances();

        return app(BookingPolicy::class)->readAsDoctor($new, $this->booking->refresh())->allowed();
    };

    expect($mayRead())->toBeFalse();
    app(GiveConsultConsent::class)->handle($this->user, $this->person->id, $consult, $this->consent->version, 'en');
    expect($mayRead())->toBeTrue();
});

it('gives everything back until the new start, also in the last hour', function (string $how): void {
    if ($how === 'moved') {
        DoctorOutFixtures::reschedule($this->login, $this->booking, DoctorOutFixtures::time($this->doctor, '2027-01-18 10:00'));
    } else {
        DoctorOutFixtures::pass($this->login, $this->booking, DoctorOutFixtures::colleague($this->doctor, 500), 500);
    }
    $this->clock->advance('2 days 20 hours 55 minutes');
    app()->forgetScopedInstances();
    $done = app(CancelBooking::class)->handle($this->booking->id, CancelBy::side($this->user, 10000, null, MyBookingFixtures::version($this->booking->id)));

    expect([$done->status, $done->refund_bp])->toBe(['cancelled', 10000]);
})->with(['moved', 'passed']);

it('"fits me" is said once, by the side, and only for a time the doctor chose', function (): void {
    $agree = fn (?User $as = null): string => wp19b_word(fn () => app(AgreeToNewTime::class)->handle($as ?? $this->user, $this->person->id, $this->booking->id));
    expect($agree())->toBe('not_open_any_more');

    DoctorOutFixtures::reschedule($this->login, $this->booking, DoctorOutFixtures::time($this->doctor, '2027-01-19 10:00'));
    [$stranger] = BookingFixtures::signedUp();
    expect($agree($stranger))->toBe('404')->and($agree())->toBe('went through');
    $at = DB::table('booking_moves')->value('agreed_at');
    $this->clock->advance('5 minutes');
    expect($agree())->toBe('went through')->and(DB::table('booking_moves')->value('agreed_at'))->toBe($at)->not->toBeNull()
        ->and(AccessFixtures::audits('booking.new_time_agreed'))->toHaveCount(1);
});

it('lets the patient move again at once after the doctor moved them, without using up a move', function (): void {
    DoctorOutFixtures::reschedule($this->login, $this->booking, DoctorOutFixtures::time($this->doctor, '2027-01-18 10:00'));
    $this->clock->advance('2 days 20 hours 30 minutes');
    app()->forgetScopedInstances();
    app(MoveBooking::class)->handle($this->user, $this->person->id, $this->booking->id, DoctorOutFixtures::time($this->doctor, '2027-01-20 09:00'), MyBookingFixtures::version($this->booking->id));

    expect(DB::table('booking_moves')->orderBy('moved_at')->pluck('cause')->all())->toBe(['doctor_moved', 'doctor_out']);
});
