<?php

declare(strict_types=1);

use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Sms\SmsAnswer;
use App\Core\Phone\BdPhone;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Jobs\TellPatientsDoctorIsOutJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Support\Models\SupportTask;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\SupportFixtures;

/*
 * News of a booking that must arrive and reached nobody of the patient's side puts the booking on the call list of the office
 * (plan-WP-15 decision 7 and the note of 27 Dec): the SMS failed, or the office has switched it off. Only where a call is of use, and
 * never for what the patient's side did itself.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->sms = FakeSmsGateway::bind();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->office = SupportFixtures::staff();
    $this->booking = MyBookingFixtures::paid($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $this->clock->advance('1 minute');
});

function wp15bOfficeCancels(): Booking
{
    app()->forgetScopedInstances();

    return app(CancelBooking::class)->handle(test()->booking->id, CancelBy::office(test()->office, true, null, 'The room is flooded', MyBookingFixtures::version(test()->booking->id)));
}

function wp15bDoctorOut(): void
{
    OfficeFixtures::leave(test()->booking->refresh());
    app()->forgetScopedInstances();
    app()->call([new TellPatientsDoctorIsOutJob, 'handle']);
}

/** A quarter of an hour: after a clear "no" the delivery tries three times more (MessageDelivery). @return list<string> the states of the tasks "did not arrive" */
function wp15bUndelivered(): array
{
    foreach (['1 minute', '3 minutes', '11 minutes', '1 minute'] as $later) {
        test()->clock->advance($later);
        app()->forgetScopedInstances();
        MessageFixtures::minute();
    }

    return SupportTask::query()->where('kind', 'undelivered')->pluck('status')->all();
}

function wp15bNotFollowed(): int
{
    return MessageLog::query()->needsFollowUp()->count();
}

it('puts the booking on the list when the news could not be delivered, once', function (): void {
    $this->sms->says(SmsAnswer::refused('wrong_number'));
    wp15bOfficeCancels();

    expect(wp15bUndelivered())->toBe(['open'])->and(wp15bUndelivered())->toBe(['open'])->and(wp15bNotFollowed())->toBe(0);
    $task = SupportFixtures::task('undelivered');
    expect([$task->source_type, $task->source_id, $task->booking_id, $task->person_id])->toBe(['booking', $this->booking->id, $this->booking->id, $this->person->id]);

    $row = SupportFixtures::page($this->office, '/admin/support/tasks')['list']['data'][0];
    expect($row['phone'])->toBe(BdPhone::mask((string) $this->user->phone_enc))->and($row['bookingUrl'])->toBe("/admin/bookings/{$this->booking->id}");
});

it('calls nobody when one of the side has got it', function (): void {
    BookingFixtures::caregiver($this->person, ['bookings']);
    $this->sms->says(SmsAnswer::accepted('T-1'), SmsAnswer::refused('wrong_number'));
    wp15bOfficeCancels();

    expect(wp15bUndelivered())->toBe([])->and(wp15bNotFollowed())->toBe(0);
});

it('waits while one of them may still get it', function (): void {
    BookingFixtures::caregiver($this->person, ['bookings']);
    $this->sms->says(SmsAnswer::later(3600), SmsAnswer::refused('wrong_number'));
    wp15bOfficeCancels();
    expect(wp15bUndelivered())->toBe([])->and(wp15bNotFollowed())->toBe(1);

    $this->clock->advance('61 minutes');
    wp15bUndelivered();
    expect(wp15bUndelivered())->toBe(['open'])->and(wp15bNotFollowed())->toBe(0);
});

it('does not call the patient about what they did themselves', function (): void {
    $this->sms->says(SmsAnswer::refused('wrong_number'));
    MyBookingFixtures::cancel($this->user, $this->booking->id, 10000);

    expect(wp15bUndelivered())->toBe([])->and(wp15bNotFollowed())->toBe(0);
});

it('puts it on the list too when the SMS is switched off, and the log says why none went', function (): void {
    MessageFixtures::setting('notifications.sms_by_notice', ['booking_changed' => false]);
    wp15bOfficeCancels();

    expect(MessageLog::query()->where('template_key', 'booking.cancelled')->get()->map(fn (MessageLog $row): array => [$row->user_id, $row->status, $row->reason, $row->body_enc])->all())
        ->toBe([[$this->user->id, 'skipped', 'sms_off', null]])
        ->and(wp15bUndelivered())->toBe(['open']);
});

it('leaves a doctor who cannot come to the list of the bookings while the SMS is switched off', function (): void {
    MessageFixtures::setting('notifications.sms_by_notice', ['booking_changed' => false]);
    wp15bDoctorOut();

    expect(wp15bUndelivered())->toBe([])->and(wp15bNotFollowed())->toBe(0);
});

it('calls about a doctor who cannot come when the SMS failed, but not when the office has called already', function (bool $isCalled): void {
    $this->sms->says(SmsAnswer::refused('wrong_number'));
    wp15bDoctorOut();
    if ($isCalled) {
        DB::table('bookings')->where('id', $this->booking->id)->update(['doctor_out_called_at' => $this->clock->now(), 'doctor_out_called_by' => $this->office->id]);
    }

    expect(wp15bUndelivered())->toBe($isCalled ? [] : ['open']);
})->with([false, true]);

it('comes back with the next news after the first call has ended', function (): void {
    $this->sms->says(SmsAnswer::refused('wrong_number'));
    wp15bDoctorOut();
    wp15bUndelivered();
    $task = SupportFixtures::task('undelivered');
    SupportFixtures::post($this->office, "/admin/support/tasks/{$task->id}/outcome", ['reached' => true, 'note' => 'Knows it'])->assertSessionHasNoErrors();
    expect(wp15bUndelivered())->toBe(['done']);

    wp15bOfficeCancels();
    expect(wp15bUndelivered())->toBe(['open']);
});

it('calls nobody when the patient has answered meanwhile', function (): void {
    $this->sms->says(SmsAnswer::refused('wrong_number'));
    wp15bDoctorOut();
    $this->clock->advance('1 minute');
    MyBookingFixtures::cancel($this->user, $this->booking->id, 10000);

    expect(wp15bUndelivered())->toBe([])->and(wp15bNotFollowed())->toBe(0);
});

it('calls nobody about a consult whose time has come, or a person who is on the way to deletion', function (string $why): void {
    $this->sms->says(SmsAnswer::refused('wrong_number'));
    wp15bDoctorOut();
    $why === 'its time has come' ? $this->clock->set('2027-01-17 03:00:00') : DeletionFixtures::off($this->person);

    expect(wp15bUndelivered())->toBe([]);
})->with(['its time has come', 'on the way to deletion']);
