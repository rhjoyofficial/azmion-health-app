<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Modules\Booking\Actions\Queue\AcceptOffer;
use App\Modules\Booking\Events\OfferChanged;
use App\Modules\Booking\Events\QueueMoved;
use App\Modules\Booking\Support\BookingProblem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

/* The duty doctor says yes (plan-WP-12 decision 39). */

beforeEach(function (): void {
    Queue::fake();
    $this->clock = Q::boot();
    $this->doctor = RosterFixtures::doctor();
    $this->shift = Q::shift($this->doctor);
    $this->booking = Q::inLine();
    Q::tick();
    $this->entry = Q::entry($this->booking);
});

it('gives the patient to the doctor: booking, entry, consult, seat, notice, news', function (): void {
    Event::fake([QueueMoved::class, OfferChanged::class]);
    $this->clock->advance('29 seconds');
    $booking = app(AcceptOffer::class)->handle(Q::login($this->doctor), $this->entry->id);

    expect($booking)->status->toBe('assigned')->doctor_id->toBe($this->doctor->id)->label->toBe('first')
        ->and(Q::entry($booking))->status->toBe('assigned')->assigned_doctor_id->toBe($this->doctor->id)->assigned_how->toBe('offer_accepted')->offered_doctor_id->toBeNull()
        ->and(DB::table('consults')->where('booking_id', $booking->id)->first(['doctor_id', 'duty_shift_id', 'status']))->toEqual((object) ['doctor_id' => $this->doctor->id, 'duty_shift_id' => $this->shift->id, 'status' => 'waiting'])
        ->and(Q::seat($this->shift, $this->doctor))->toBe('busy')
        ->and(Q::told('booking.queue_doctor_found'))->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'booking.assigned')->count())->toBe(1);
    Event::assertDispatched(QueueMoved::class, 1);
    Event::assertDispatched(OfferChanged::class, 1);
});

it('gives the same booking again on a second press', function (): void {
    $login = Q::login($this->doctor);
    app(AcceptOffer::class)->handle($login, $this->entry->id);
    expect(app(AcceptOffer::class)->handle($login, $this->entry->id)->id)->toBe($this->booking->id)
        ->and(DB::table('booking_status_history')->where('booking_id', $this->booking->id)->where('to_status', 'assigned')->count())->toBe(1);
});

it('refuses one second too late and changes nothing', function (): void {
    $this->clock->advance('30 seconds');
    expect(fn () => app(AcceptOffer::class)->handle(Q::login($this->doctor), $this->entry->id))->toThrow(BookingProblem::class, 'offer_expired')
        ->and(Q::state($this->booking))->toBe(['in_queue', 'offered', null, 'waiting'])->and(Q::seat($this->shift, $this->doctor))->toBe('available');
    // Also when the runner has taken the offer back meanwhile.
    Q::tick();
    expect(fn () => app(AcceptOffer::class)->handle(Q::login($this->doctor), $this->entry->id))->toThrow(BookingProblem::class, 'offer_expired');
});

it('asks the doctor again', function (string $table, array $change): void {
    DB::table($table)->when($table === 'doctors', fn ($query) => $query->where('id', $this->doctor->id))
        ->when($table === 'duty_shift_members', fn ($query) => $query->where('doctor_id', $this->doctor->id))->update($change);
    expect(fn () => app(AcceptOffer::class)->handle(Q::login($this->doctor), $this->entry->id))->toThrow(BookingProblem::class, 'offer_expired')
        ->and(Q::state($this->booking)[0])->toBe('in_queue');
})->with([
    'registration over' => ['doctors', ['credentials_valid_until' => '2027-01-14']],
    'switched off' => ['duty_shift_members', ['availability' => 'off']],
    'shift over' => ['duty_shifts', ['ends_at' => '2027-01-15 05:59:00+00']],
]);

it('is a 404 for a doctor of another shift, for an unknown id and for a suspended doctor, and a refusal without the right', function (): void {
    $stranger = RosterFixtures::doctor();
    expect(fn () => app(AcceptOffer::class)->handle(Q::login($stranger), $this->entry->id))->toThrow(NotFoundHttpException::class)
        ->and(fn () => app(AcceptOffer::class)->handle(Q::login($this->doctor), $this->booking->id))->toThrow(NotFoundHttpException::class);
    [$patient] = BookingFixtures::signedUp();
    expect(fn () => app(AcceptOffer::class)->handle($patient, $this->entry->id))->toThrow(AuthorizationException::class);
    DB::table('doctors')->where('id', $this->doctor->id)->update(['status' => 'suspended', 'is_bookable' => false]);
    expect(fn () => app(AcceptOffer::class)->handle(Q::login($this->doctor), $this->entry->id))->toThrow(NotFoundHttpException::class);
});

it('does not give the patient to a doctor who came to their side after the offer', function (): void {
    DB::table('bookings')->where('id', $this->booking->id)->update(['booked_by_user_id' => $this->doctor->user_id]);
    expect(fn () => app(AcceptOffer::class)->handle(Q::login($this->doctor), $this->entry->id))->toThrow(BookingProblem::class, 'offer_expired')
        ->and(Q::seat($this->shift, $this->doctor))->toBe('available');
});

it('names the doctor to the patient without a health word', function (): void {
    app(AcceptOffer::class)->handle(Q::login($this->doctor), $this->entry->id);
    $notice = Notification::query()->where('template_key', 'booking.queue_doctor_found')->sole();
    expect($notice->body_enc)->toContain('Test Doctor')->not->toContain('{{');
});
