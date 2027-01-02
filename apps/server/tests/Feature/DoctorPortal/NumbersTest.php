<?php

declare(strict_types=1);

use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\DoctorPortal\Actions\Numbers\ReadNumbers;
use App\Modules\DoctorPortal\Jobs\DailyStatsJob;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Support\Jobs\CountReviewsJob;
use App\Modules\Support\Models\Review;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RatingFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\RxFixtures;

uses(RefreshDatabase::class);

/* The numbers of a doctor (plan-WP-19 decision 25, FR-DPT-06): counted from the rows, by the day of Bangladesh, and never who gave which star. */

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = RxFixtures::bootWithRoles();
    $this->clock->set('2027-01-15 06:00:00');
    [$this->consult, $this->login] = RxFixtures::treating();
    $this->doctorId = (string) $this->consult->doctor_id;
    $this->numbers = fn (): array => app(ReadNumbers::class)->handle($this->doctorId);
    $this->night = fn () => app()->call([new DailyStatsJob, 'handle']);
});

/** The consult of the test ended at this time after 10 minutes, its patient had waited 5, and it was closed. */
function numbersClosed(string $consultId, string $endedAt): void
{
    $end = CarbonImmutable::parse($endedAt, 'UTC');
    // A table with checks that still wait for the end of the transaction can not be altered.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('ALTER TABLE consults DISABLE TRIGGER USER');
    DB::table('consults')->where('id', $consultId)->update([
        'started_at' => $end->subMinutes(10), 'ended_at' => $end, 'status' => 'closed', 'close_kind' => 'no_prescription', 'closed_at' => $end, 'checklist_done_at' => $end,
        'close_reason_enc' => 'x', 'closed_by' => DB::table('users')->value('id'), 'service_outcome' => 'enough',
    ]);
    DB::statement('ALTER TABLE consults ENABLE TRIGGER USER');
    // The hour of a sold time never moves; the test needs it five minutes before the call.
    DB::statement('ALTER TABLE bookings DISABLE TRIGGER USER');
    DB::table('bookings')->where('id', DB::table('consults')->where('id', $consultId)->value('booking_id'))->update(['scheduled_start' => $end->subMinutes(15)]);
    DB::statement('ALTER TABLE bookings ENABLE TRIGGER USER');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

it('counts a finished consult today, with its length and the wait of the patient', function (): void {
    expect(($this->numbers)()['spans']['today'])->toBe(['consults' => 0, 'waitSeconds' => null, 'lengthSeconds' => null, 'noShows' => 0]);
    numbersClosed($this->consult->id, '2027-01-15 05:00:00');

    expect(($this->numbers)()['spans']['today'])->toBe(['consults' => 1, 'waitSeconds' => 300, 'lengthSeconds' => 600, 'noShows' => 0])
        ->and(($this->numbers)()['spans']['month']['consults'])->toBe(1);
});

it('keeps the day of Bangladesh, writes it again without a double, and corrects it', function (): void {
    // 14 January, 17:59 UTC is 23:59 in Dhaka; one minute later is the 15th.
    numbersClosed($this->consult->id, '2027-01-14 17:59:00');
    ($this->night)();
    ($this->night)();
    $row = DB::table('doctor_daily_stats')->sole();
    expect($row)->day->toBe('2027-01-14')->consults->toBe(1)->avg_wait_s->toBe(300)->avg_duration_s->toBe(600)
        ->and(($this->numbers)()['spans'])->today->consults->toBe(0)->week->consults->toBe(1);

    numbersClosed($this->consult->id, '2027-01-14 18:01:00');
    ($this->night)();
    expect(DB::table('doctor_daily_stats')->where('day', '2027-01-14')->value('consults'))->toBe(0)
        ->and(($this->numbers)()['spans'])->today->consults->toBe(1)->week->consults->toBe(1);
});

it('counts a patient who did not come, unless the office said that it was none', function (): void {
    $id = DB::table('no_show_records')->insertGetId(['booking_id' => $this->consult->booking_id, 'party' => 'patient', 'detected_at' => '2027-01-15 05:00:00', 'rule_snapshot' => '{}', 'fee_taka' => 0]);
    expect(($this->numbers)()['spans']['today']['noShows'])->toBe(1);
    DB::table('no_show_records')->where('id', $id)->update(['overridden_at' => now(), 'overridden_by' => $this->login->id, 'override_reason' => 'The line of the patient broke']);

    expect(($this->numbers)()['spans']['today']['noShows'])->toBe(0);
});

it('shows the stars the public sees and no live ones, so that a single review moves nothing on the page', function (): void {
    $published = fn (array $stars) => RatingFixtures::published(OfficeFixtures::office(['OPS']), $this->doctorId, $stars);
    $count = fn () => app()->call([new CountReviewsJob, 'handle']);
    expect(($this->numbers)()['stars'])->toBeNull();
    MessageFixtures::setting('reviews.ratings_enabled', true);
    $published([5, 4, 5, 4, 3]);
    // Five are approved, and the public has no number before the count of the month (plan-WP-15 decisions 37 and 38).
    expect(($this->numbers)()['stars'])->toBe(['average' => null, 'fewest' => 5]);
    $count();
    expect(($this->numbers)()['stars'])->toBe(['average' => 4.2, 'fewest' => 5]);

    // One more that waits is approved: nothing by the day, the night or the first of the next month says that somebody gave one star.
    $booking = Booking::factory()->create(['slot_id' => BookingFixtures::slot($this->doctorId, '2027-03-01 09:00')]);
    $last = Review::factory()->create(['consult_id' => Consult::factory()->closed()->create(['booking_id' => $booking->id])->id, 'rating' => 1, 'comment_enc' => null]);
    $page = fn (): array => array_diff_key(($this->numbers)(), ['countedAt' => 0]);
    $before = $page();
    RatingFixtures::set($last, RatingFixtures::approval(OfficeFixtures::office(['OPS'])));
    expect($page())->toBe($before);
    $this->clock->set('2027-01-16 06:00:00');
    ($this->night)();
    expect($page()['stars'])->toBe($before['stars']);
    $this->clock->set('2027-01-31 19:00:00');
    $count();
    expect(($this->numbers)()['stars'])->toBe(['average' => 4.2, 'fewest' => 5]);

    // With two others it is a group of three, and the number moves.
    $published([4, 4]);
    $count();
    expect(($this->numbers)()['stars'])->toBe(['average' => 3.8, 'fewest' => 5]);
});

it('gives a doctor the own numbers without money, and the office those of anybody by role', function (): void {
    $page = $this->get('/console/performance')->assertOk();
    expect((string) json_encode($page->viewData('page')['props']['numbers']))->not->toContain('taka')->not->toContain('earn');
    RosterFixtures::doctor(['DUT'], 'Kamal Uddin');
    $other = Doctor::query()->where('full_name', 'Kamal Uddin')->sole();
    $this->get("/admin/doctors/{$other->id}/performance")->assertForbidden();

    OfficeFixtures::signIn(OfficeFixtures::office(['ADM']));
    // Somebody who only applied has no numbers to look at.
    $this->get("/admin/doctors/{$this->doctorId}/performance")->assertNotFound();
    DB::table('doctors')->where('id', $this->doctorId)->update(['approved_at' => '2027-01-01 05:00:00']);
    $this->get("/admin/doctors/{$this->doctorId}/performance")->assertOk();
    OfficeFixtures::signIn(OfficeFixtures::office(['OPS']));
    $this->get("/admin/doctors/{$this->doctorId}/performance")->assertForbidden();
});

describe('the approver, who reads sums and nobody (RL-12)', function (): void {
    beforeEach(function (): void {
        DB::table('doctors')->where('id', $this->doctorId)->update(['approved_at' => '2027-01-01 05:00:00']);
        $this->day = fn (string $day, int $consults, int $noShows = 0) => DB::table('doctor_daily_stats')->insert([
            'doctor_id' => $this->doctorId, 'day' => $day, 'consults' => $consults, 'no_shows' => $noShows, 'avg_wait_s' => 300, 'avg_duration_s' => 600,
            'rating_count' => 0, 'rating_sum' => 0, 'earnings_taka' => 0,
        ]);
        $this->read = function (string ...$roles): array {
            app()->forgetScopedInstances();
            OfficeFixtures::signIn(OfficeFixtures::office($roles));

            return $this->get("/admin/doctors/{$this->doctorId}/performance")->assertOk()->viewData('page')['props']['numbers'];
        };
    });

    it('is not told a number under 5, nor the averages over so few', function (): void {
        ($this->day)('2027-01-14', 4, 2);
        ($this->day)('2027-01-03', 9, 5);
        $numbers = ($this->read)('APR');

        expect($numbers['spans'])->toBe([
            'today' => ['consults' => 0, 'waitSeconds' => null, 'lengthSeconds' => null, 'noShows' => 0],
            'week' => ['consults' => null, 'waitSeconds' => null, 'lengthSeconds' => null, 'noShows' => null],
            'month' => ['consults' => 13, 'waitSeconds' => 300, 'lengthSeconds' => 600, 'noShows' => 7],
        ])->and($numbers['hiddenUnder'])->toBe(5);
    });

    it('is not told it by two numbers either: 7 days and 30 days would say how many lie between', function (): void {
        ($this->day)('2027-01-14', 6, 5);
        ($this->day)('2027-01-03', 2, 6);
        $spans = ($this->read)('APR')['spans'];

        expect($spans['week'])->consults->toBe(6)->noShows->toBe(5)
            ->and($spans['month'])->toBe(['consults' => null, 'waitSeconds' => null, 'lengthSeconds' => null, 'noShows' => 11]);
    });

    it('hides nothing from whoever reads the rows, also when they approve as well', function (array $roles): void {
        ($this->day)('2027-01-14', 4, 2);
        $numbers = ($this->read)(...$roles);

        expect($numbers['spans']['week'])->toBe(['consults' => 4, 'waitSeconds' => 300, 'lengthSeconds' => 600, 'noShows' => 2])
            ->and($numbers['hiddenUnder'])->toBeNull();
    })->with(['the admin' => [['ADM']], 'the medical lead' => [['ML']], 'a medical lead who approves' => [['ML', 'APR']]]);
});
