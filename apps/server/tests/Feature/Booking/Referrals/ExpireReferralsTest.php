<?php

declare(strict_types=1);

use App\Core\Queues\QueueName;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Actions\Referrals\BookReferral;
use App\Modules\Booking\Jobs\ExpireReferralsJob;
use App\Modules\Booking\Support\PaidBy;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\ReferralFixtures as R;

uses(RefreshDatabase::class);

/* A referral nobody answered or booked ends by itself (plan-WP-12 decision 43). One that has a booking waits for what comes of it. */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->to = CalendarFixtures::doctor();
    $this->consult = R::over($this->user, $this->person, CalendarFixtures::doctor());
    $this->referral = R::waits($this->consult, $this->to);
    $this->look = fn () => app()->call([new ExpireReferralsJob, 'handle']);
});

it('looks every hour, one at a time, where the work for the night stands', function (): void {
    $event = collect(app(Schedule::class)->events())->sole(fn ($one): bool => $one->description === ExpireReferralsJob::class);

    expect([$event->expression, $event->withoutOverlapping])->toBe(['35 * * * *', true])->and((new ExpireReferralsJob)->queue)->toBe(QueueName::Maintenance->value);
});

it('closes what is over, asked or agreed, and nothing before its time', function (): void {
    $agreed = R::yes($this->user, $this->person->id, R::waits($this->consult, $this->to, ['kind' => 'second_opinion']));
    $this->clock->advance('29 days 23 hours');
    ($this->look)();
    expect([R::state($this->referral)[0], R::state($agreed)[0]])->toBe(['proposed', 'patient_consented']);

    $this->clock->advance('1 hour');
    ($this->look)();
    expect([R::state($this->referral)[0], R::state($agreed)[0]])->toBe(['expired', 'expired'])
        ->and(DB::table('audit_logs')->where('action', 'referral.expired')->count())->toBe(2);
});

it('leaves one alone whose booking waits for its payment', function (): void {
    R::yes($this->user, $this->person->id, $this->referral);
    DB::table('referrals')->where('id', $this->referral->id)->update(['expires_at' => now()->addMinute()]);
    $order = BookingFixtures::order($this->user, $this->person->id, BookingFixtures::slot($this->to, '2027-01-17 09:00'));
    $booking = app(BookReferral::class)->handle($this->user, $this->person->id, $this->referral->id, $order);
    $this->clock->advance('2 minutes');
    ($this->look)();
    expect(R::state($this->referral)[0])->toBe('patient_consented');

    app(ConfirmBooking::class)->handle($booking->id, PaidBy::free(), $this->user);
    ($this->look)();
    expect(R::state($this->referral)[0])->toBe('booked');
});

it('finds them by the index of the open ones', function (): void {
    DB::enableQueryLog();
    ($this->look)();
    $asked = array_values(array_filter(DB::getQueryLog(), fn (array $one): bool => str_starts_with($one['query'], 'select') && str_contains($one['query'], 'from "referrals"')));
    DB::disableQueryLog();

    expect($asked)->toHaveCount(1)->and(IndexPlan::of($asked[0]['query'], $asked[0]['bindings']))->toContain('referrals_open_expiry_index');
});
