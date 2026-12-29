<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Ui\Words;
use App\Modules\Booking\Models\Booking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * "Called" on the call list (plan-WP-12 decision 31): who and when, once, and only while the doctor cannot come.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->staff = OfficeFixtures::office();
    OfficeFixtures::signIn($this->staff);
    $this->booking = OfficeFixtures::confirmed($this->user, $this->person->id, $this->doctor, '2027-01-17 09:00');
    $this->url = "/admin/bookings/{$this->booking->id}/called";
    $this->called = fn (): array => [$this->booking->refresh()->doctor_out_called_at?->toIso8601ZuluString(), $this->booking->doctor_out_called_by];
});

it('writes who called and when, goes back to the list as it was, and leaves the mark of the job alone', function (): void {
    OfficeFixtures::leave($this->booking);
    DB::table('bookings')->where('id', $this->booking->id)->update(['doctor_out_since' => '2027-01-15 05:00:00+00']);
    $list = OfficeFixtures::LIST.'?filter%5Bdoctor_out%5D=1';
    OfficeFixtures::post($this->url, [], $list)->assertStatus(303)->assertRedirect(url($list))->assertSessionHasNoErrors();

    expect(($this->called)())->toBe(['2027-01-15T06:00:00Z', $this->staff->id])
        ->and($this->booking->doctor_out_since?->toIso8601ZuluString())->toBe('2027-01-15T05:00:00Z')
        ->and($this->booking->status)->toBe('confirmed');
    $audit = AccessFixtures::audits('booking.office_called');
    expect($audit)->toHaveCount(1)
        ->and([$audit[0]->actor_user_id, $audit[0]->actor_role, $audit[0]->subject_id])->toBe([$this->staff->id, 'OPS', $this->booking->id])
        ->and((string) json_encode($audit[0]))->not->toContain('Rahima');
});

it('keeps the first call: a second press and a colleague change nothing, and get no error', function (): void {
    OfficeFixtures::leave($this->booking);
    OfficeFixtures::post($this->url);
    $this->clock->advance('10 minutes');
    OfficeFixtures::post($this->url)->assertStatus(303)->assertSessionHasNoErrors();
    OfficeFixtures::signIn(OfficeFixtures::office(['OPS'], 'Rafiq Office'));
    OfficeFixtures::post($this->url)->assertStatus(303)->assertSessionHasNoErrors();

    expect(($this->called)())->toBe(['2027-01-15T06:00:00Z', $this->staff->id])
        ->and(AccessFixtures::audits('booking.office_called'))->toHaveCount(1);
});

it('refuses to note a call nobody needs', function (Closure $given): void {
    OfficeFixtures::leave($this->booking);
    $given($this->booking);
    $answer = OfficeFixtures::post($this->url);

    $answer->assertStatus(303);
    expect(PeopleFixtures::errors($answer))->toBe(['form' => Words::get('booking_errors.called_not_needed')])
        ->and(($this->called)())->toBe([null, null])
        ->and(AccessFixtures::audits('booking.office_called'))->toBe([]);
})->with([
    'the doctor can come after all' => [fn (Booking $booking) => DB::table('schedule_exceptions')->where('doctor_id', $booking->doctor_id)->delete()],
    'cancelled meanwhile' => [fn (Booking $booking) => DB::table('bookings')->where('id', $booking->id)->update(['status' => 'cancelled', 'cancelled_at' => now()])],
    'it has begun' => [function (Booking $booking): void {
        test()->clock->set($booking->scheduled_start);
        OfficeFixtures::signIn(test()->staff);
    }],
]);

it('does not make the page of the patient old: they move or cancel while the office is on the phone', function (): void {
    OfficeFixtures::leave($this->booking);
    $before = [ETag::forModel($this->booking), $this->booking->refresh()->updated_at->toIso8601String()];
    $this->clock->advance('1 minute');
    OfficeFixtures::post($this->url)->assertStatus(303)->assertSessionHasNoErrors();

    expect(($this->called)()[1])->toBe($this->staff->id)
        ->and([ETag::forModel($this->booking), $this->booking->updated_at->toIso8601String()])->toBe($before);
});
