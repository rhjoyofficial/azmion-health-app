<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Jobs\ReleaseUnpaidBookingsJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Booking\Support\PaidBy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * A time that is held, given up and held again is a time nobody else can buy (plan-WP-12 decision 17, corrected 26 Dec 2026): an
 * unpaid booking the patient's side cancelled counts like one that ran out, for the login that held it.
 */

beforeEach(function (): void {
    // 12:00 on 15 January in Dhaka. A login may let 5 times go in 24 hours, and holds 2 at once.
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->slot = BookingFixtures::slot($this->doctor, '2027-01-18 09:00');
});

function wp12a_gave_hold(): Booking
{
    app()->forgetScopedInstances();

    return BookingFixtures::held(test()->user, test()->person->id, test()->slot);
}

/** Held, and given up nine minutes later by this login. */
function wp12a_gave_up(int $times, ?User $by = null): void
{
    for ($i = 0; $i < $times; $i++) {
        $held = wp12a_gave_hold();
        test()->clock->advance('9 minutes');
        MyBookingFixtures::cancel($by ?? test()->user, $held->id, null);
    }
}

function wp12a_gave_ran_out(int $times): void
{
    for ($i = 0; $i < $times; $i++) {
        $held = wp12a_gave_hold();
        test()->clock->advance('11 minutes');
        app()->call([new ReleaseUnpaidBookingsJob, 'handle']);
        expect($held->refresh()->status)->toBe('expired');
    }
}

/** Another hold is refused, and the time stays on sale. */
function wp12a_gave_no(): BookingProblem
{
    $count = Booking::query()->count();
    try {
        wp12a_gave_hold();
    } catch (BookingProblem $no) {
        expect(Booking::query()->count())->toBe($count)->and(CalendarFixtures::state(test()->slot)[0])->toBe('open');

        return $no;
    }
    test()->fail('the time was held once more');
}

it('refuses the sixth hold after five that were given up, and says when it is possible again', function (): void {
    wp12a_gave_up(5);
    $no = wp12a_gave_no();

    // The first was given up at 12:09, so the four after it do not fill the limit from 12:09 tomorrow.
    expect([$no->problem, $no->status, $no->field, $no->facts])
        ->toBe(['too_many_unpaid', 409, 'unpaid', ['reason' => 'lapsed', 'limit' => 5, 'again_at' => '2027-01-16T06:09:00Z']]);

    $this->clock->set('2027-01-16 06:08:59');
    expect(wp12a_gave_no()->facts['again_at'])->toBe('2027-01-16T06:09:00Z');
    $this->clock->set('2027-01-16 06:09:00');
    expect(wp12a_gave_hold()->status)->toBe('pending_payment');
});

it('counts those that ran out and those that were given up together', function (): void {
    wp12a_gave_ran_out(3);
    wp12a_gave_up(1);
    expect(wp12a_gave_hold()->status)->toBe('pending_payment');
    $this->clock->advance('1 minute');
    MyBookingFixtures::cancel($this->user, Booking::query()->where('status', 'pending_payment')->sole()->id, null);

    // The first of them ran out at 12:10.
    expect(wp12a_gave_no()->facts)->toBe(['reason' => 'lapsed', 'limit' => 5, 'again_at' => '2027-01-16T06:10:00Z']);
});

it('counts for the login that held it, whoever of the side gave it up', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'act_for']);
    wp12a_gave_up(5, by: $caregiver);

    expect(wp12a_gave_no()->facts['reason'])->toBe('lapsed');
    app()->forgetScopedInstances();
    expect(BookingFixtures::held($caregiver, $this->person->id, $this->slot)->status)->toBe('pending_payment');
});

it('does not count what the office ended', function (): void {
    for ($i = 0; $i < 6; $i++) {
        $held = wp12a_gave_hold();
        app()->forgetScopedInstances();
        app(CancelBooking::class)->handle($held->id, CancelBy::office(AccessFixtures::staff(), false, null, 'The doctor asked', MyBookingFixtures::version($held->id)));
    }

    expect(wp12a_gave_hold()->status)->toBe('pending_payment');
});

it('does not count a booking that was confirmed once, whoever ended it', function (string $who): void {
    for ($i = 0; $i < 6; $i++) {
        $held = wp12a_gave_hold();
        app(ConfirmBooking::class)->handle($held->id, PaidBy::practice(), $this->user);
        if ($who === 'patient') {
            MyBookingFixtures::cancel($this->user, $held->id, 10000);
        } else {
            // What the job of decision 31 leaves behind: the system ended it, because the doctor could not come.
            $held->refresh()->forceFill(['cancelled_at' => $this->clock->now()])->transitionTo('cancelled', 'doctor_unavailable');
            CalendarFixtures::release($this->slot);
        }
        $this->clock->advance('1 minute');
    }

    expect(wp12a_gave_hold()->status)->toBe('pending_payment');
})->with(['patient', 'system']);

it('says it in the language of the reader, with the time in Dhaka and the phone of the office', function (string $locale, string $words): void {
    app(SettingsService::class)->asSystem()->set('brand.support_phone', '09612 345678', SettingScope::global(), 'Test');
    wp12a_gave_up(5);
    App::setLocale($locale);

    expect(wp12a_gave_no()->words())->toBe($words);
})->with([
    'en' => ['en', 'In the last 24 hours, times were held again and again and not paid for. You can book again from 16/01/2027 12:09 pm. If you need help, call our office: 09612 345678.'],
    'bn' => ['bn', 'গত ২৪ ঘণ্টায় অনেকবার সময় ধরে রাখা হয়েছে, কিন্তু টাকা দেওয়া হয়নি। 16/01/2027 12:09 pm থেকে আবার বুক করতে পারবেন। সাহায্য লাগলে আমাদের অফিসে ফোন করুন: 09612 345678।'],
]);

it('never says a minute that is still too early', function (): void {
    $this->clock->advance('30 seconds');
    wp12a_gave_up(5);
    App::setLocale('en');
    $no = wp12a_gave_no();

    expect($no->facts['again_at'])->toBe('2027-01-16T06:10:00Z')->and($no->words())->toContain('16/01/2027 12:10 pm');
});

it('keeps the words "pay or cancel one" for the times that are held now', function (): void {
    wp12a_gave_hold();
    app()->forgetScopedInstances();
    BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-19 09:00'));
    App::setLocale('en');
    app()->forgetScopedInstances();
    $this->slot = BookingFixtures::slot($this->doctor, '2027-01-20 09:00');
    $no = wp12a_gave_no();

    expect($no->facts)->toBe(['reason' => 'unpaid', 'limit' => 2])->and($no->words())->toContain('Pay or cancel one');
});

it('answers the app with the reason and the moment', function (): void {
    wp12a_gave_up(5);
    $answer = PeopleFixtures::api('post', '/api/v1/bookings', [
        'person_id' => $this->person->id, 'slot_id' => $this->slot, 'mode' => 'video', 'fee_shown_taka' => BookingFixtures::FEE,
        'danger_check_id' => BookingFixtures::clearCheck($this->user, $this->person->id),
    ], [...PeopleFixtures::app($this->user), 'Idempotency-Key' => (string) Str::uuid7()]);

    $answer->assertStatus(409)->assertJson(['code' => 'too_many_unpaid', 'reason' => 'lapsed', 'limit' => 5, 'again_at' => '2027-01-16T06:09:00Z']);
});

it('describes the setting as what it counts, in both languages', function (): void {
    $en = json_decode((string) file_get_contents(lang_path('json/settings_catalogue/en.json')), true);
    $bn = json_decode((string) file_get_contents(lang_path('json/settings_catalogue/bn.json')), true);
    $key = 'settings_catalogue.booking.max_lapsed_per_day.description';

    expect($en[$key])->toContain('ran out')->toContain('cancelled')
        ->and($bn[$key])->toContain('মেয়াদ')->toContain('বাতিল');
});
