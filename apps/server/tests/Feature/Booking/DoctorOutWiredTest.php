<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Jobs\TellPatientsDoctorIsOutJob;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Doctors\Actions\Schedule\AddScheduleException;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Enums\ExceptionKind;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\ScheduleFixtures;

uses(RefreshDatabase::class);

/* plan-WP-12 decision 31: the news of a doctor who cannot come starts by itself, at once from the calendar and every five minutes. */

it('tells the patient in the moment the doctor takes a leave over a paid time', function (): void {
    FlowsFixtures::boot();
    BookingFixtures::shop();
    [$user, $person] = BookingFixtures::signedUp();
    $doctorId = CalendarFixtures::doctor();
    CalendarFixtures::everyDay($doctorId, '09:00', '12:00');
    DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($doctorId));
    $booking = MyBookingFixtures::paid($user, $person->id, CalendarFixtures::slotAt($doctorId, '2027-01-18 10:00'));
    $login = User::query()->findOrFail(DB::table('doctors')->where('id', $doctorId)->value('user_id'));

    $this->actingAs($login);
    app(AddScheduleException::class)->handle($doctorId, ScheduleFixtures::exception(ExceptionKind::Leave, '2027-01-18 08:00', '2027-01-18 12:00'), $login);

    expect($booking->refresh()->doctor_out_since)->not->toBeNull()
        ->and(AccessFixtures::notices($user, BookingNotices::DOCTOR_CANNOT_COME))->toBe(1);
});

it('looks every five minutes too, one run at a time', function (): void {
    $events = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event): bool => $event->description === TellPatientsDoctorIsOutJob::class));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('*/5 * * * *')
        ->and($events[0]->withoutOverlapping)->toBeTrue();
});
