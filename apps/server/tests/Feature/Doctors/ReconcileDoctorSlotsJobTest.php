<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Doctors\Jobs\ReconcileDoctorSlotsJob;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CalendarFixtures;

/*
 * The per-doctor slot job (plan-WP-11 decision 37).
 */

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->doctor = CalendarFixtures::doctor();
    CalendarFixtures::everyDay($this->doctor, '09:00', '09:30');
});

it('makes the slots, moves the horizon mark, and changes nothing when it runs twice', function (): void {
    $rows = fn (): array => DB::table('slots')->where('doctor_id', $this->doctor)->orderBy('id')->get()->all();
    ReconcileDoctorSlotsJob::dispatchSync($this->doctor);
    $first = $rows();
    ReconcileDoctorSlotsJob::dispatchSync($this->doctor);

    expect($first)->toHaveCount(31)
        ->and($rows())->toEqual($first)
        ->and(DB::table('doctor_calendars')->where('doctor_id', $this->doctor)->value('generated_through'))->toBe('2027-02-15');

    $this->clock->set('2027-01-15 18:00:00'); // the next day in Dhaka
    ReconcileDoctorSlotsJob::dispatchSync($this->doctor);
    expect($rows())->toHaveCount(32);
});

it('has a doctor who is gone pass without a word', function (): void {
    ReconcileDoctorSlotsJob::dispatchSync('00000000-0000-7000-8000-000000000000');
    expect(DB::table('doctor_calendars')->where('doctor_id', '00000000-0000-7000-8000-000000000000')->exists())->toBeFalse();
});

it('waits once per doctor, and once more as soon as the waiting one has started', function (): void {
    Queue::fake();
    $other = CalendarFixtures::doctor();
    ReconcileDoctorSlotsJob::dispatch($this->doctor);
    ReconcileDoctorSlotsJob::dispatch($this->doctor);
    ReconcileDoctorSlotsJob::dispatch($other);
    Queue::assertPushed(ReconcileDoctorSlotsJob::class, 2);

    // What the worker does before it runs the job: the mark is given back at the start, not at the end.
    expect(new ReconcileDoctorSlotsJob($this->doctor))->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class);
    (new UniqueLock(Cache::store()))->release(Queue::pushed(ReconcileDoctorSlotsJob::class)->first());
    ReconcileDoctorSlotsJob::dispatch($this->doctor);
    Queue::assertPushed(ReconcileDoctorSlotsJob::class, 3);
});

it('is queued only once the transaction that asked for it has committed', function (): void {
    Queue::fake();
    DB::transaction(function (): void {
        ReconcileDoctorSlotsJob::queueFor([$this->doctor]);
        Queue::assertNothingPushed();
    });
    Queue::assertPushed(ReconcileDoctorSlotsJob::class, fn (ReconcileDoctorSlotsJob $job): bool => $job->doctorId === $this->doctor);

    Queue::fake();
    try {
        DB::transaction(function (): void {
            ReconcileDoctorSlotsJob::queueFor([CalendarFixtures::doctor()]);
            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }
    Queue::assertNothingPushed();
});
