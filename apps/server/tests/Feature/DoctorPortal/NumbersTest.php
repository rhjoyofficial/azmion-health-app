<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Modules\DoctorPortal\Actions\Numbers\ReadNumbers;
use App\Modules\DoctorPortal\Jobs\DailyStatsJob;
use App\Modules\Doctors\Models\Doctor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MessageFixtures;
use Tests\Support\OfficeFixtures;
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

function numbersStar(string $doctorId, int $stars, string $at): void
{
    [$consult] = RxFixtures::treating();
    foreach (['bookings' => ['id' => $consult->booking_id], 'consults' => ['id' => $consult->id]] as $table => $row) {
        DB::statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
        DB::table($table)->where($row)->update(['doctor_id' => $doctorId]);
        DB::statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
    }
    DB::table('reviews')->insert(['consult_id' => $consult->id, 'author_user_id' => DB::table('users')->value('id'), 'author_side' => 'patient', 'rating' => $stars, 'status' => 'approved', 'moderated_at' => $at]);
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

it('shows stars only while patients may give them, and never from too few', function (): void {
    expect(($this->numbers)()['stars'])->toBeNull();
    MessageFixtures::setting('reviews.ratings_enabled', true);
    foreach ([5, 4, 5, 4] as $stars) {
        numbersStar($this->doctorId, $stars, '2027-01-15 05:00:00');
    }
    expect(app(SettingsService::class)->int('reports.min_cell_size'))->toBe(5)
        ->and(($this->numbers)()['stars'])->toBe(['average' => null, 'fewest' => 5]);
    numbersStar($this->doctorId, 3, '2027-01-15 05:00:00');

    expect(($this->numbers)()['stars'])->toBe(['average' => 4.2, 'fewest' => 5]);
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
