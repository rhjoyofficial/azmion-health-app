<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Notifier;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Actions\Booking\MoveBooking;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Jobs\TellPatientsDoctorIsOutJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\PaidBy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\FlowsFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;

uses(RefreshDatabase::class);

/*
 * The SMS and the mail of a booking (plan-WP-15 decisions 8 to 13): to whom they go, what they never say, and that they are asked
 * again when they leave: is the booking still what the text says, and does this login still see it?
 */

beforeEach(function (): void {
    // 12:00 on 15 January in Dhaka.
    $this->clock = FlowsFixtures::boot();
    $this->sms = FakeSmsGateway::bind();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctorId = CalendarFixtures::doctor();
    $this->doctor = User::query()->findOrFail(DB::table('doctors')->where('id', $this->doctorId)->value('user_id'));
    $this->slot = BookingFixtures::slot($this->doctorId, '2027-01-17 09:00');
});

/** @return list<string> "whose" of every SMS row of this text; the test gives the names */
function textedTo(string $key, string $channel = 'sms'): array
{
    return MessageLog::query()->where('channel', $channel)->where('template_key', $key)->orderBy('user_id')->pluck('user_id')->all();
}

/** The rows are written, and their jobs stand still. */
function paidQuietly(User $by, ?string $slot = null): Booking
{
    return Queue::fakeFor(fn (): Booking => MyBookingFixtures::paid($by, test()->person->id, $slot ?? test()->slot));
}

function moveTo(Booking $booking, string $slotId): void
{
    app()->forgetScopedInstances();
    app(MoveBooking::class)->handle(test()->user, $booking->person_id, $booking->id, $slotId, MyBookingFixtures::version($booking->id));
}

function rowOfText(string $key): MessageLog
{
    return MessageLog::query()->where('channel', 'sms')->where('template_key', $key)->latest('id')->firstOrFail();
}

it('writes one SMS for a confirmed booking, to the own login of the patient, with a date and a time and no name', function (): void {
    BookingFixtures::caregiver($this->person, ['bookings']);
    $booking = MyBookingFixtures::paid($this->user, $this->person->id, $this->slot);

    $row = rowOfText(BookingNotices::CONFIRMED);
    expect(textedTo(BookingNotices::CONFIRMED))->toBe([$this->user->id])
        ->and($row)->status->toBe('sent')->circle->toBe('side')->person_id->toBe($this->person->id)->about_type->toBe('booking')->about_id->toBe($booking->id)
        ->and($row->valid_until?->equalTo($booking->scheduled_start))->toBeTrue()
        ->and($this->sms->handed[0]->body)->toContain('17/01/2027')->toContain('9:00')
        ->and(DB::table('notifications')->where('template_key', BookingNotices::CONFIRMED)->count())->toBe(2);
});

it('texts who booked when the patient has no login, and a manager when that one is not on the side any more', function (): void {
    $child = BookingFixtures::child($this->person);
    $caregiver = BookingFixtures::caregiver($child, ['bookings', 'payments', 'consult_on_behalf'], invitedBy: $this->user);
    app()->forgetScopedInstances();
    $first = BookingFixtures::slot($this->doctorId, '2027-01-17 10:00');
    $second = BookingFixtures::slot($this->doctorId, '2027-01-17 11:00');
    MyBookingFixtures::paid($caregiver, $child->id, $first);
    expect(textedTo(BookingNotices::CONFIRMED))->toBe([$caregiver->id]);

    $booking = BookingFixtures::held($caregiver, $child->id, $second);
    DB::table('caregiver_links')->where('caregiver_user_id', $caregiver->id)->update(['status' => 'revoked', 'revoked_at' => $this->clock->now()]);
    app()->forgetScopedInstances();
    app(ConfirmBooking::class)->handle($booking->id, PaidBy::checkout('checkout'));

    expect(textedTo(BookingNotices::CONFIRMED))->toEqualCanonicalizing([$caregiver->id, $this->user->id]);
});

it('texts everybody of the side when they must not miss it', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    $booking = MyBookingFixtures::paid($this->user, $this->person->id, $this->slot);
    MyBookingFixtures::cancel($this->user, $booking->id, 10000);

    expect(textedTo(BookingNotices::CANCELLED))->toEqualCanonicalizing([$this->user->id, $caregiver->id])
        ->and(MessageLog::query()->where('template_key', BookingNotices::CANCELLED)->where('must_arrive', false)->count())->toBe(0);
});

it('does not send what is not true any more: confirmed and cancelled at once, or moved', function (): void {
    $booking = paidQuietly($this->user);
    Queue::fakeFor(fn () => MyBookingFixtures::cancel($this->user, $booking->id, 10000));
    MessageFixtures::send(rowOfText(BookingNotices::CONFIRMED)->id);
    MessageFixtures::send(rowOfText(BookingNotices::CANCELLED)->id);

    expect(rowOfText(BookingNotices::CONFIRMED))->status->toBe('skipped')->reason->toBe('not_true_any_more')
        ->and(rowOfText(BookingNotices::CANCELLED)->status)->toBe('sent');
});

it('knows the time a text was written for', function (): void {
    $booking = paidQuietly($this->user);
    $to = BookingFixtures::slot($this->doctorId, '2027-01-17 12:00');
    Queue::fakeFor(fn () => moveTo($booking, $to));
    MessageFixtures::send(rowOfText(BookingNotices::CONFIRMED)->id);
    MessageFixtures::send(rowOfText(BookingNotices::MOVED)->id);

    expect(rowOfText(BookingNotices::CONFIRMED)->reason)->toBe('not_true_any_more')->and(rowOfText(BookingNotices::MOVED)->status)->toBe('sent');
});

it('does not send it to a caregiver who was removed, or from whom the consult was hidden meanwhile', function (string $how, string $reason): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments', 'consult_on_behalf']);
    app()->forgetScopedInstances();
    $booking = Queue::fakeFor(function (): Booking {
        $booking = MyBookingFixtures::paid($this->user, $this->person->id, $this->slot);
        MyBookingFixtures::cancel($this->user, $booking->id, 10000);

        return $booking;
    });
    $how === 'hidden' ? MyBookingFixtures::hide($booking, $caregiver)
        : DB::table('caregiver_links')->where('caregiver_user_id', $caregiver->id)->update(['status' => 'revoked', 'revoked_at' => $this->clock->now()]);
    app()->forgetScopedInstances();
    $row = MessageLog::query()->where('template_key', BookingNotices::CANCELLED)->where('user_id', $caregiver->id)->sole();
    MessageFixtures::send($row->id);

    expect($row->refresh())->status->toBe('skipped')->reason->toBe($reason);
})->with([['removed', 'not_in_circle'], ['hidden', 'not_in_circle']]);

it('texts the doctor only when it begins within a day, and mails always', function (): void {
    MyBookingFixtures::paid($this->user, $this->person->id, $this->slot);
    expect(textedTo(BookingNotices::FOR_DOCTOR_NEW))->toBe([])->and(textedTo(BookingNotices::FOR_DOCTOR_NEW, 'email'))->toBe([$this->doctor->id]);

    MyBookingFixtures::paid($this->user, $this->person->id, BookingFixtures::slot($this->doctorId, '2027-01-16 11:59'));
    expect(textedTo(BookingNotices::FOR_DOCTOR_NEW))->toBe([$this->doctor->id]);
});

/** The doctors of CalendarFixtures have an address and no number. */
function givePhone(User $user, string $phone): void
{
    $user->forceFill(['phone_enc' => $phone, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone)])->save();
}

/** @return array<string, string> "the text, the way" => what became of it, for every message of this login */
function whatBecameOf(User $user): array
{
    return MessageLog::query()->where('user_id', $user->id)->orderBy('id')->get()
        ->mapWithKeys(fn (MessageLog $row): array => [$row->template_key.', '.$row->channel => trim($row->status.' '.$row->reason)])->all();
}

it('reaches the doctor of the booking, who has no right on the person: booked, moved and cancelled', function (): void {
    // "logged": the mailer of the tests writes the mail down instead of sending it.
    givePhone($this->doctor, MessageFixtures::NUMBER);
    $booking = MyBookingFixtures::paid($this->user, $this->person->id, $this->slot);
    expect(app(PersonAccess::class)->anyBasis($this->doctor, $this->person->id))->toBeNull()
        ->and(whatBecameOf($this->doctor))->toBe([BookingNotices::FOR_DOCTOR_NEW.', email' => 'logged']);

    // It begins within a day now, so the SMS goes too.
    moveTo($booking, BookingFixtures::slot($this->doctorId, '2027-01-16 10:00'));
    MyBookingFixtures::cancel($this->user, $booking->id, 5000);

    expect(whatBecameOf($this->doctor))->toEqual([
        BookingNotices::FOR_DOCTOR_NEW.', email' => 'logged',
        BookingNotices::FOR_DOCTOR_MOVED.', email' => 'logged', BookingNotices::FOR_DOCTOR_MOVED.', sms' => 'sent',
        BookingNotices::FOR_DOCTOR_CANCELLED.', email' => 'logged', BookingNotices::FOR_DOCTOR_CANCELLED.', sms' => 'sent',
    ])->and($this->sms->numbers())->toContain(MessageFixtures::NUMBER);
});

it('tells no other doctor about a booking', function (): void {
    $booking = MyBookingFixtures::paid($this->user, $this->person->id, $this->slot);
    $other = User::query()->findOrFail(DB::table('doctors')->where('id', CalendarFixtures::doctor())->value('user_id'));
    givePhone($other, MessageFixtures::NUMBER);
    app(Notifier::class)->notify($other, BookingNotices::FOR_DOCTOR_NEW, ['date' => '17/01/2027', 'time' => '9:00'], validUntil: $booking->scheduled_start,
        about: new MessageAbout('booking', $booking->id));

    expect(whatBecameOf($other))->toEqual([BookingNotices::FOR_DOCTOR_NEW.', email' => 'skipped not_in_circle', BookingNotices::FOR_DOCTOR_NEW.', sms' => 'skipped not_in_circle']);
});

it('asks who the doctor is when it leaves, not when it was written', function (): void {
    givePhone($this->doctor, MessageFixtures::NUMBER);
    $booking = paidQuietly($this->user);
    // As if a colleague had taken it over meanwhile.
    DB::table('doctors')->where('id', $booking->doctor_id)->update(['user_id' => User::factory()->create(['account_kind' => 'doctor'])->id]);
    MessageFixtures::send(MessageLog::query()->where('user_id', $this->doctor->id)->sole()->id);

    expect(whatBecameOf($this->doctor))->toBe([BookingNotices::FOR_DOCTOR_NEW.', email' => 'skipped not_in_circle']);
});

it('tells the same change once, and the same time again when they moved away and back', function (): void {
    MessageFixtures::setting('booking.max_reschedules', 3);
    $booking = MyBookingFixtures::paid($this->user, $this->person->id, $this->slot);
    $notices = app(BookingNotices::class);
    $notices->patient($booking, BookingNotices::CONFIRMED);
    $notices->patient($booking, BookingNotices::CONFIRMED);
    expect(AccessFixtures::notices($this->user, BookingNotices::CONFIRMED))->toBe(1)->and($this->sms->handed)->toHaveCount(1);

    $other = BookingFixtures::slot($this->doctorId, '2027-01-17 12:00');
    foreach ([$other, $this->slot, $other] as $to) {
        moveTo($booking, $to);
    }
    expect(AccessFixtures::notices($this->user, BookingNotices::MOVED))->toBe(3);
});

it('writes the text of a booking that was cancelled after its start, too', function (): void {
    $booking = MyBookingFixtures::paid($this->user, $this->person->id, $this->slot);
    $this->clock->set(DhakaTime::fromDhaka('2027-01-17 09:10'));
    $booking->forceFill(['cancelled_at' => $this->clock->now(), 'cancel_reason' => 'x'])->transitionTo(BookingStatus::Cancelled, 'office', $this->user);
    app(BookingNotices::class)->patient($booking, BookingNotices::CANCELLED);

    expect(rowOfText(BookingNotices::CANCELLED))->status->toBe('sent')->valid_until->toBeNull();
});

it('puts a booking whose doctor cannot come on the call list of the office, also when no SMS goes', function (): void {
    $this->withoutVite();
    MessageFixtures::setting('notifications.sms_by_notice', ['booking_changed' => false]);
    $booking = MyBookingFixtures::paid($this->user, $this->person->id, $this->slot);
    OfficeFixtures::leave($booking);
    app()->forgetScopedInstances();
    app()->call([new TellPatientsDoctorIsOutJob, 'handle']);
    OfficeFixtures::signIn(OfficeFixtures::office());

    // One row says that the SMS is switched off (15b); nothing leaves.
    expect(MessageLog::query()->where('channel', 'sms')->where('template_key', BookingNotices::DOCTOR_CANNOT_COME)->pluck('reason')->all())->toBe(['sms_off'])
        ->and($this->sms->numbers())->not->toContain($this->user->phone_enc)
        ->and(AccessFixtures::notices($this->user, BookingNotices::DOCTOR_CANNOT_COME))->toBe(1)
        ->and(array_column(OfficeFixtures::rows('?filter[doctor_out]=1'), 'number'))->toBe([$booking->number]);
});
