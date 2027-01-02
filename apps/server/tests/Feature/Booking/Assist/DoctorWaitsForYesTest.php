<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Calls\Actions\Consent\AgreeByVoice;
use App\Modules\Calls\Actions\Consent\ConfirmSpokenConsent;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Jobs\BringBackupInJob;
use App\Modules\Calls\Jobs\SealTrackJob;
use App\Modules\Calls\Support\BesideTheCall;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Payments\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\BesideFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\DoctorOutFixtures;
use Tests\Support\FakeRecorder;
use Tests\Support\HelperFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures;

uses(RefreshDatabase::class);

/*
 * A booking made beside a health worker has no yes to the doctor until the patient reads out a code or says it in the call. Found on
 * 2 Jan 2027: the page of the worker said "The patient has said yes" from the first moment, and the doctor could read the form and the
 * history. Until the yes the doctor sees when, the first name and the age (decision of 2 Jan 2027, as after a dangerous value).
 */

/** @return array{0: bool, 1: bool} may the doctor read the booking, and the record of the person? */
function yes26_reads(string $doctorId, string $bookingId, string $personId): array
{
    app()->forgetScopedInstances();
    $access = app(BookingAccess::class);

    return [$access->doctorServesId($doctorId, $bookingId), $access->doctorReadsPerson($doctorId, $personId)];
}

it('shows the worker that nobody has said yes, until the code was read out, and again after another doctor took over', function (): void {
    $beside = BesideFixtures::open();
    $booking = $beside->booked();
    $consent = fn (): array => $beside->visit("bookings/{$booking->id}")->assertOk()->json('props.consent');

    expect($consent()['isGiven'])->toBeFalse()->and(array_column($consent()['texts'], 'locale'))->toEqualCanonicalizing(['bn', 'en']);

    $beside->send("bookings/{$booking->id}/consent", ['code' => $beside->yesCode($booking)])->assertSessionMissing('auth_problem');
    expect($consent()['isGiven'])->toBeTrue()->and($consent()['texts'])->toBe([]);

    $beside->send("bookings/{$booking->id}/pay", ['use_wallet' => false, 'total' => BookingFixtures::FEE]);
    $payment = Payment::query()->sole();
    PayFixtures::press($payment->id);
    PayFixtures::check($payment->id);
    DoctorOutFixtures::pass(DoctorOutFixtures::login($beside->doctor), $booking->refresh(), DoctorOutFixtures::colleague($beside->doctor, BookingFixtures::FEE, BesideFixtures::START), BookingFixtures::FEE, at: BesideFixtures::START);
    expect($consent()['isGiven'])->toBeFalse()->and($consent()['texts'])->not->toBe([]);
});

it('opens nothing of a patient to the doctor before the code, and everything at once after it', function (): void {
    $beside = BesideFixtures::open();
    $booking = $beside->booked();
    $beside->send("bookings/{$booking->id}/pay", ['use_wallet' => false, 'total' => BookingFixtures::FEE]);
    $payment = Payment::query()->sole();
    PayFixtures::press($payment->id);
    PayFixtures::check($payment->id);
    $code = $beside->yesCode($booking);
    $row = fn (): array => OfficeFixtures::props('/console/bookings?day=2027-01-17')['bookings']['data'][0];

    expect(yes26_reads($beside->doctor, $booking->id, $booking->person_id))->toBe([false, false]);
    OfficeFixtures::signIn(DoctorOutFixtures::login($beside->doctor), Surface::Console);
    expect($row())->toMatchArray(['waitsForYes' => true, 'asksAloud' => true, 'hasForm' => false, 'hasVoice' => false, 'url' => null])
        ->and($row()['patientName'])->not->toContain(' ')
        ->and(OfficeFixtures::visit("/console/bookings/{$booking->id}")->status())->toBe(404);

    test()->flushSession();
    AccessFixtures::signIn($beside->worker, stepUp: false);
    $beside->send("bookings/{$booking->id}/consent", ['code' => $code])->assertSessionMissing('auth_problem');
    expect(ConsentRecord::query()->where('context', 'consult')->count())->toBe(1)
        ->and(yes26_reads($beside->doctor, $booking->id, $booking->person_id))->toBe([true, true]);
    OfficeFixtures::signIn(DoctorOutFixtures::login($beside->doctor), Surface::Console);
    expect($row())->toMatchArray(['waitsForYes' => false, 'asksAloud' => false, 'url' => "/console/bookings/{$booking->id}"])
        ->and(OfficeFixtures::visit("/console/bookings/{$booking->id}")->status())->toBe(200);
});

it('opens everything at once after the yes that the doctor heard in the call', function (): void {
    Queue::fake([SealTrackJob::class, BringBackupInJob::class]);
    $scene = CallScene::booked(agreed: false);
    $worker = HelperFixtures::worker();
    DB::table('bookings')->where('id', $scene->bookingId)->update(['assisted_by_user_id' => $worker->id]);
    DB::table('consults')->where('id', $scene->consultId)->update(['assisted_by_user_id' => $worker->id, 'recording_mode' => 'audio_video']);
    BesideFixtures::session($worker, $scene->patient, $scene->person);
    FakeRecorder::bind($scene->server);
    $scene->clock->set(CalendarFixtures::at(CallScene::AT));
    // The patient has no phone of their own in the room: the worker holds it.
    $scene->enter($scene->doctorLogin);
    $scene->enter($worker);
    $scene->run(15);
    $scene->clock->advance('1 second');
    $scene->start();
    $mayChat = fn (): bool => app(BesideTheCall::class)->mayRead($scene->consultRow(), CallRole::Doctor);
    $patient = function () use ($scene): array {
        OfficeFixtures::signIn($scene->doctorLogin, Surface::Console);

        return OfficeFixtures::visit("/console/consults/{$scene->consultId}/call")->assertOk()->viewData('page')['props']['patient'];
    };

    expect($scene->session()->gate_reason)->toBe('consent_talk')->and(yes26_reads($scene->doctor->id, $scene->bookingId, $scene->person->id))->toBe([false, false])
        ->and($mayChat())->toBeFalse()->and($patient()['name'])->not->toContain(' ')->and($patient()['sex'])->toBeNull();

    foreach ([[AgreeByVoice::class, 30], [ConfirmSpokenConsent::class, 0]] as [$step, $seconds]) {
        $scene->clock->advance('1 second');
        app()->forgetScopedInstances();
        app($step)->handle($scene->doctorLogin, $scene->consultId);
        $scene->run($seconds);
    }
    expect(ConsentRecord::query()->where('consult_id', $scene->consultId)->sole()->only(['method', 'given_by_user_id']))->toBe(['method' => 'doctor_verbal', 'given_by_user_id' => $scene->patient->id])
        ->and(yes26_reads($scene->doctor->id, $scene->bookingId, $scene->person->id))->toBe([true, true])
        ->and($mayChat())->toBeTrue()->and($patient()['name'])->toBe($scene->person->display_name);
});

it('leaves a booking that a caregiver made as it was', function (): void {
    $scene = CallScene::booked(agreed: false, child: true);

    expect(Booking::query()->findOrFail($scene->bookingId)->acting_for)->toBeTrue()
        ->and(yes26_reads($scene->doctor->id, $scene->bookingId, $scene->person->id))->toBe([true, true]);
});
