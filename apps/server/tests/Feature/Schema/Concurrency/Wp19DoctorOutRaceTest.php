<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Crypto\InviteCodeMac;
use App\Core\Time\TestClock;
use App\Modules\Accounts\Actions\Invitations\AcceptInvitation;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\DoctorOut\AnswerPass;
use App\Modules\Booking\Jobs\PassOfferLapseJob;
use App\Modules\Booking\Jobs\TellPatientsDoctorIsOutJob;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Booking\Support\ShownConsent;
use App\Modules\DoctorPortal\Support\Intervention;
use App\Modules\Foundation\Models\UserRole;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorOutFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PassMoneyStandIn;
use Tests\Support\RacePair;

/*
 * The races of a doctor who cannot come (plan-WP-19, "Races"): two connections that commit, at READ COMMITTED and at REPEATABLE READ, in
 * both orders. Whatever wins: one doctor, one booked time, one answer, and no time that stays held for nobody.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    PassMoneyStandIn::bind();
    $this->marker = (string) Str::uuid7();
    $this->pair = new RacePair;
    // Who may act for a doctor is a right, and both connections ask for it.
    $this->pair->committed(fn () => DB::table('permissions')->doesntExist() ? (new PermissionCatalogueSeeder)->run() : null);
    [$this->user, $this->personId, $this->doctor, $this->login, $this->old, $this->booking, $this->same, $this->dear] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        [$user, $person] = BookingFixtures::patient();
        // The answer to a dearer doctor is a right of the patient's role; every other step of the patient asks for none.
        UserRole::factory()->code('PAT')->create(['user_id' => $user->id]);
        $doctor = CalendarFixtures::doctor();
        DoctorOutFixtures::works($doctor);
        $old = BookingFixtures::slot($doctor, DoctorOutFixtures::AT);
        $booking = MyBookingFixtures::paid($user, $person->id, $old);

        return [$user, $person->id, $doctor, DoctorOutFixtures::login($doctor), $old, $booking, DoctorOutFixtures::colleague($doctor, 500), DoctorOutFixtures::colleague($doctor, 800)];
    });
    $this->version = $this->pair->on(fn (): string => MyBookingFixtures::version($this->booking->id));
    [$this->sameSlot, $this->dearSlot] = $this->pair->on(fn (): array => [DoctorOutFixtures::slotOf($this->same), DoctorOutFixtures::slotOf($this->dear)]);
    $this->consent = new ShownConsent($this->pair->on(fn (): int => (int) DB::table('consent_documents')->where('key', 'consult_consent')->where('locale', 'en')->where('status', 'published')->value('version')), 'en');
    /** [booking status, whose, old time, time of the same price, time of the dearer one] */
    $this->end = fn (): array => $this->pair->on(function (): array {
        $row = DB::table('bookings')->where('id', $this->booking->id)->first();

        return [
            $row->status, [$this->doctor => 'first', $this->same => 'same', $this->dear => 'dear'][$row->doctor_id],
            CalendarFixtures::state($this->old)[0], CalendarFixtures::state($this->sameSlot)[0], CalendarFixtures::state($this->dearSlot)[0],
        ];
    });
    $this->count = fn (string $table): int => $this->pair->on(fn (): int => DB::table($table)->where('booking_id', $this->booking->id)->count());
});

afterEach(function (): void {
    // The grants have no id of their own, so RacePair does not find them.
    $this->pair->on(fn () => DB::transaction(function (): void {
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::delete('DELETE FROM role_permissions WHERE permission_id >= ?::uuid', [$this->marker]);
    }));
    $this->pair->down();
});

function wp19b_race_patientCancels(): string
{
    app()->forgetScopedInstances();

    return app(CancelBooking::class)->handle(test()->booking->id, CancelBy::side(test()->user, 10000, null, test()->version))->status;
}

function wp19b_race_pass(string $to, int $taka, ?string $key = null): string
{
    return DoctorOutFixtures::pass(test()->login, test()->booking, $to, $taka, $key, test()->version)->decision;
}

/** An offer that stands, and its answers from two sides. */
function wp19b_race_offer(): Intervention
{
    $offer = test()->pair->committed(fn (): Intervention => DoctorOutFixtures::pass(test()->login, test()->booking, test()->dear, 800, null, test()->version));
    test()->clock->advance('1 minute');
    test()->version = test()->pair->on(fn (): string => MyBookingFixtures::version(test()->booking->id));

    return $offer;
}

function wp19b_race_answer(string $how, Intervention $offer): string
{
    app()->forgetScopedInstances();
    $answer = app(AnswerPass::class);
    match ($how) {
        'yes' => $answer->payLater(test()->user, test()->personId, test()->booking->id, $offer->id, test()->consent),
        'no' => $answer->decline(test()->user, test()->personId, test()->booking->id, $offer->id),
        'over' => $answer->lapse($offer->id),
    };

    return $how;
}

it('counts a double tap once, whatever was tapped', function (string $level, string $what): void {
    $key = '01942f00-0000-7000-8000-0000000000aa';
    $new = $this->pair->committed(fn (): string => BookingFixtures::slot($this->doctor, '2027-01-19 09:00'));
    $tap = fn (): string => match ($what) {
        'cancel' => DoctorOutFixtures::cancel($this->login, $this->booking, $key, $this->version)->id,
        'pass' => DoctorOutFixtures::pass($this->login, $this->booking, $this->same, 500, $key, $this->version)->id,
        'offer' => DoctorOutFixtures::pass($this->login, $this->booking, $this->dear, 800, $key, $this->version)->id,
        default => DoctorOutFixtures::reschedule($this->login, $this->booking, $new, $key, $this->version)->id,
    };

    $answer = $this->pair->raceThenAgain($level, $tap, $tap);

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()
        ->and($answer['value'])->toBe($this->pair->on(fn (): string => (string) DB::table('booking_interventions')->where('booking_id', $this->booking->id)->sole()->id))
        ->and(($this->count)('support_tasks'))->toBe(1)
        ->and($this->pair->on(fn (): int => DB::table('schedule_exceptions')->where('doctor_id', $this->doctor)->count()))->toBe(1);
})->with(RacePair::LEVELS)->with(['cancel', 'pass', 'offer', 'another time']);

it('the patient cancels while the doctor gives them away: one of the two, everything back, no time lost', function (string $level, bool $passFirst): void {
    $pass = fn (): string => wp19b_race_pass($this->same, 500);
    $cancel = fn (): string => wp19b_race_patientCancels();

    $answer = $passFirst ? $this->pair->raceThenAgain($level, $pass, $cancel) : $this->pair->raceThenAgain($level, $cancel, $pass);

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toContain($passFirst ? 'StaleWrite' : 'not_open_any_more')
        ->and(($this->end)())->toBe($passFirst ? ['confirmed', 'same', 'void', 'booked', 'open'] : ['cancelled', 'first', 'open', 'open', 'open'])
        ->and(($this->count)('booking_interventions'))->toBe($passFirst ? 1 : 0);
})->with(RacePair::LEVELS)->with(['the pass first' => [true], 'the cancel first' => [false]]);

it('two doctors give their patients to one free time: one gets it, the other is told it is gone', function (string $level): void {
    [$login, $booking, $version] = $this->pair->committed(function (): array {
        [$user, $person] = BookingFixtures::patient();
        $doctor = CalendarFixtures::doctor(priced: false);
        DB::table('doctor_specialities')->where('doctor_id', $doctor)->update(['speciality_id' => CalendarFixtures::primary($this->doctor)]);
        $booking = MyBookingFixtures::paid($user, $person->id, BookingFixtures::slot($doctor, DoctorOutFixtures::AT));

        return [DoctorOutFixtures::login($doctor), $booking, MyBookingFixtures::version($booking->id)];
    });

    $answer = $this->pair->raceThenAgain($level,
        fn (): string => wp19b_race_pass($this->same, 500),
        fn (): string => DoctorOutFixtures::pass($login, $booking, $this->same, 500, null, $version)->decision,
    );

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'slot_taken'])
        ->and($this->pair->on(fn (): ?string => DB::table('slots')->where('id', $this->sameSlot)->value('booking_id')))->toBe($this->booking->id)
        ->and($this->pair->on(fn (): int => DB::table('booking_interventions')->where('booking_id', $booking->id)->count()))->toBe(0);
})->with(RacePair::LEVELS);

it('two answers to one offer: the first counts, and the held time ends with it', function (string $level, string $first, string $second, ?string $hears): void {
    $offer = wp19b_race_offer();
    if ($first === 'over' || $second === 'over') {
        // The yes was pressed in time, and the time ends while it waits: in this test both read the clock of the end.
        $this->clock->advance('29 minutes');
    }
    $answer = $this->pair->raceThenAgain($level, fn (): string => wp19b_race_answer($first, $offer), fn (): string => wp19b_race_answer($second, $offer));

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBe($hears)
        ->and(($this->end)())->toBe($first === 'yes' ? ['confirmed', 'dear', 'void', 'open', 'booked'] : ['confirmed', 'first', 'booked', 'open', 'open'])
        ->and($this->pair->on(fn (): string => DB::table('booking_interventions')->where('id', $offer->id)->value('patient_decision')))->toBe(['yes' => 'accepted', 'no' => 'declined', 'over' => 'lapsed'][$first]);
})->with(RacePair::LEVELS)->with([
    'yes, then no' => ['yes', 'no', 'offer_over'], 'no, then yes' => ['no', 'yes', 'offer_over'], 'yes twice' => ['yes', 'yes', null],
    'over, then yes' => ['over', 'yes', 'offer_over'], 'over, then no' => ['over', 'no', 'offer_over'], 'over twice' => ['over', 'over', null],
]);

it('the doctor cancels at the moment of the yes', function (string $level, bool $yesFirst): void {
    $offer = wp19b_race_offer();
    $yes = fn (): string => wp19b_race_answer('yes', $offer);
    $cancel = fn (): string => DoctorOutFixtures::cancel($this->login, $this->booking, null, $this->version)->action;

    $answer = $yesFirst ? $this->pair->raceThenAgain($level, $yes, $cancel) : $this->pair->raceThenAgain($level, $cancel, $yes);

    // After the yes it is another doctor's booking, so for the first one it does not exist any more.
    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toContain($yesFirst ? 'NotFoundHttpException' : 'offer_over')
        ->and(($this->end)())->toBe($yesFirst ? ['confirmed', 'dear', 'void', 'open', 'booked'] : ['cancelled', 'first', 'void', 'open', 'open']);
})->with(RacePair::LEVELS)->with(['the yes first' => [true], 'the cancel first' => [false]]);

it('the call begins at the moment the doctor cancels: the call stands', function (string $level): void {
    $this->pair->committed(function (): void {
        $consult = DB::table('consults')->where('booking_id', $this->booking->id);
        $yes = ConsentRecord::factory()->create(['person_id' => $this->personId, 'context' => 'consult', 'consult_id' => $consult->value('id')]);
        $consult->update(['consent_record_id' => $yes->id]);
    });
    $answer = $this->pair->raceThenAgain($level,
        fn (): int => DB::update("UPDATE consults SET status = 'in_progress', started_at = ? WHERE booking_id = ?", ['2027-01-15 06:00:00+00', $this->booking->id]),
        fn (): string => DoctorOutFixtures::cancel($this->login, $this->booking, null, $this->version)->action,
    );

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'too_late_for_doctor'])->and(($this->end)()[0])->toBe('confirmed');
})->with(RacePair::LEVELS);

it('the doctor of the offer accepts the care of the patient while the patient says yes: never on both sides because of a yes that came second', function (string $level, bool $careFirst): void {
    $offer = wp19b_race_offer();
    [$carer, $invitation] = $this->pair->committed(function (): array {
        (new NotificationTemplateSeeder)->run();
        // The doctor as a patient: a second login with the same number.
        [$carer] = BookingFixtures::patient();
        $number = '+8801812345679';
        $carer->forceFill(['phone_enc' => $number, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $number)])->save();
        DoctorOutFixtures::isAlso($this->dear, $carer);
        $id = (string) Str::uuid7();
        $invitation = AccountInvitation::factory()->create(['id' => $id, 'kind' => 'caregiver', 'family_group_id' => null, 'person_id' => $this->personId, 'scopes' => ['bookings'],
            'invited_by' => $this->user->id, 'phone_hash' => $carer->phone_hash, 'phone_last3' => substr($number, -3), 'invite_code_hash' => InviteCodeMac::of($id, '123456')]);

        return [$carer, $invitation->id];
    });
    $care = function () use ($carer, $invitation): string {
        app()->forgetScopedInstances();

        return app(AcceptInvitation::class)->handle($carer, $invitation, '123456', [], [])->status;
    };
    $yes = fn (): string => wp19b_race_answer('yes', $offer);

    $answer = $careFirst ? $this->pair->raceThenAgain($level, $care, $yes) : $this->pair->raceThenAgain($level, $yes, $care);

    // After the yes the patient may still let their doctor in: they know who it is.
    expect($answer)->toBe(['waited' => true, 'value' => $careFirst ? null : 'accepted', 'error' => $careFirst ? 'offer_over' : null]);
    // The race is one transaction for each side, so the refusal took back the end of the offer too. The job of the minute ends it.
    $this->pair->committed(function (): void {
        app()->forgetScopedInstances();
        app()->call([new PassOfferLapseJob, 'handle']);
    });
    [$status, $who, , , $offered] = ($this->end)();
    expect([$status, $who, $offered])->toBe($careFirst ? ['confirmed', 'first', 'open'] : ['confirmed', 'dear', 'booked'])
        ->and($this->pair->on(fn (): string => (string) DB::table('booking_interventions')->where('id', $offer->id)->value('patient_decision')))->toBe($careFirst ? 'lapsed' : 'accepted');
})->with(RacePair::LEVELS)->with(['the care first' => true, 'the yes first' => false]);

it('two looks at the same moment after an offer has ended tell the patient once', function (string $level): void {
    $this->pair->committed(fn () => (new NotificationTemplateSeeder)->run());
    $offer = wp19b_race_offer();
    $this->pair->committed(fn (): string => wp19b_race_answer('no', $offer));
    $told = fn (): int => $this->pair->on(fn (): int => AccessFixtures::notices($this->user, BookingNotices::DOCTOR_CANNOT_COME));
    $look = function (): string {
        app()->forgetScopedInstances();
        app()->call([new TellPatientsDoctorIsOutJob([$this->old]), 'handle']);

        return 'looked';
    };
    expect($told())->toBe(0);

    $answer = $this->pair->raceThenAgain($level, $look, $look);

    expect($answer)->toBe(['waited' => true, 'value' => 'looked', 'error' => null])->and($told())->toBe(1);
})->with(RacePair::LEVELS);
