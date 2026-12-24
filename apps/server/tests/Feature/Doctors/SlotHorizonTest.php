<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Doctors\Jobs\GenerateSlotsJob;
use App\Modules\Doctors\Jobs\PruneSlotsJob;
use App\Modules\Doctors\Jobs\ReconcileDoctorSlotsJob;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CalendarFixtures;
use Tests\Support\ScheduleFixtures;

/*
 * The night run of the slots, GenerateSlotsJob (plan-WP-11 decisions 36 and 37). Now is Friday 15 January 2027, 12:00 in Dhaka.
 */

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->doctor = CalendarFixtures::doctor();
});

it('has the new last day a patient may book on sale at midnight, before the night job runs', function (): void {
    CalendarFixtures::everyDay($this->doctor, '00:00', '00:30');
    GenerateSlotsJob::dispatchSync();

    // One second into Saturday the 16th in Dhaka: 30 days ahead is 15 February.
    $this->clock->set('2027-01-15 18:00:01');
    $last = '2027-02-15';
    expect(CalendarFixtures::starts($this->doctor, $last))->toBe(['00:00']);

    $this->clock->set('2027-01-15 19:00:00');
    GenerateSlotsJob::dispatchSync();
    expect(CalendarFixtures::starts($this->doctor, '2027-02-16'))->toBe(['00:00'])
        ->and(DB::table('doctor_calendars')->where('doctor_id', $this->doctor)->value('generated_through'))->toBe('2027-02-16');
});

it('queues one job per approved doctor and no other', function (): void {
    $others = [];
    foreach (['suspended', 'left', 'draft'] as $status) {
        DB::table('doctors')->where('id', $others[] = CalendarFixtures::doctor())->update(['status' => $status, 'is_bookable' => false]);
    }
    $second = CalendarFixtures::doctor();
    Queue::fake([ReconcileDoctorSlotsJob::class]);
    GenerateSlotsJob::dispatchSync();
    expect(Queue::pushed(ReconcileDoctorSlotsJob::class)->pluck('doctorId')->sort()->values()->all())
        ->toBe(collect([$this->doctor, $second])->sort()->values()->all());
});

it('goes through many doctors in chunks, each a job of its own a few seconds later, and misses none', function (): void {
    $userId = DB::table('doctors')->where('id', $this->doctor)->value('user_id');
    expect($userId)->not->toBeNull();
    DB::statement("INSERT INTO users (account_kind, email) SELECT 'doctor', 'chunk-' || n || '@example.test' FROM generate_series(1, ?) n", [GenerateSlotsJob::CHUNK]);
    DB::statement("INSERT INTO doctors (user_id, full_name, bmdc_number, sex, languages, status, is_sample)
        SELECT id, 'Dr. Chunk', 'SAMPLE-CH-' || row_number() OVER (), 'female', '{bn}', 'approved', true FROM users WHERE email LIKE 'chunk-%'");
    Queue::fake();

    (new GenerateSlotsJob)->handle();
    Queue::assertPushed(ReconcileDoctorSlotsJob::class, GenerateSlotsJob::CHUNK);
    $next = Queue::pushed(GenerateSlotsJob::class)->sole();
    expect($next->delay)->toBe(GenerateSlotsJob::STEP_SECONDS)
        ->and($next)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($next->uniqueId())->not->toBe((new GenerateSlotsJob)->uniqueId());
    $next->handle();
    Queue::assertPushed(GenerateSlotsJob::class, 1);
    expect(Queue::pushed(ReconcileDoctorSlotsJob::class)->pluck('doctorId')->unique()->count())->toBe(GenerateSlotsJob::CHUNK + 1);
});

it('changes nothing when each of the two night jobs runs a second time', function (): void {
    CalendarFixtures::everyDay($this->doctor, '09:00', '10:00');
    ScheduleFixtures::slot($this->doctor, '2026-09-01 09:00');
    $rows = fn (): array => array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()->all(), ['slots', 'schedule_templates', 'schedule_exceptions']);
    foreach ([GenerateSlotsJob::class, PruneSlotsJob::class] as $job) {
        $job::dispatchSync();
        $after = $rows();
        $job::dispatchSync();
        expect($rows())->toEqual($after, $job);
    }
});
