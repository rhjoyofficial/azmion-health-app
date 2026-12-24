<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Jobs\ExpireCredentialsJob;
use App\Modules\Doctors\Jobs\GenerateSlotsJob;
use App\Modules\Doctors\Jobs\PruneDoctorDraftsJob;
use App\Modules\Doctors\Jobs\PruneRejectedApplicationsJob;
use App\Modules\Doctors\Jobs\PruneSlotsJob;
use App\Modules\Doctors\Jobs\ReconcileDoctorSlotsJob;
use App\Modules\Doctors\Jobs\ShiftTickJob;
use App\Modules\Doctors\Jobs\WarnCredentialsJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationErasureFixtures as Erasing;
use Tests\Support\ApplyFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\ScheduleFixtures;

/*
 * A job of the doctors that runs twice leaves the database as the first run left it (plan-WP-11, Proof, JobsTwiceTest): a
 * scheduler may start one again, and a worker may take one twice. The WHOLE database is compared, not the tables a job is
 * known to write, and one world holds work for every job.
 */

const WP11W12_SCHEDULED = [GenerateSlotsJob::class, PruneSlotsJob::class, PruneDoctorDraftsJob::class, PruneRejectedApplicationsJob::class,
    ExpireCredentialsJob::class, WarnCredentialsJob::class, ShiftTickJob::class];

beforeEach(function (): void {
    $this->clock = RosterFixtures::boot();
    ApplyFixtures::templates(Erasing::FILES_LEFT, Erasing::KEPT, 'doctor.credential_due', 'doctor.credential_expired');
    Erasing::setting('doctors.draft_keep_days', 30);
    Erasing::setting('retention.doctor_applications.rejected_days', 180);
    Erasing::setting('doctors.credential_warn_days', 30);
});

afterEach(function (): void {
    ApplyFixtures::forgetObjects();
});

/** Work for each of the jobs: returns the doctor whose free times the job of one doctor makes. */
function wp11w12_world(): string
{
    $planned = CalendarFixtures::doctor();
    CalendarFixtures::everyDay($planned, '09:00', '10:00');
    ScheduleFixtures::slot($planned, '2026-09-01 09:00');

    foreach (['draft', 'rejected'] as $status) {
        $doctor = Erasing::everywhere($status)['doctor'];
        DB::table('doctors')->where('id', $doctor->id)->update(['updated_at' => '2026-06-01 06:00:00+00']);
    }
    ReviewFixtures::doctor('2027-01-14');
    ReviewFixtures::doctor('2027-01-25');

    $boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $duty = RosterFixtures::doctor(['DUT'], 'Duty');
    $over = RosterFixtures::live($boss, [$duty], '2027-01-14 08:00', '2027-01-14 12:00');
    DB::table('duty_shift_members')->where('duty_shift_id', $over->id)->where('role', 'duty_doctor')->update(['availability' => DutyAvailability::Available->value]);
    RosterFixtures::live($boss, [$duty], '2027-01-15 10:00', '2027-01-15 16:00');
    app(Partitions::class)->ensureAll();

    return $planned;
}

/**
 * Every row of every table in one fingerprint a table. lock_seq is left out: it is the lock itself (decision 31), raised by
 * whoever takes it, and nothing reads it.
 *
 * @return array<string, string>
 */
function wp11w12_database(): array
{
    $tables = DB::select("SELECT c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition ORDER BY c.relname");
    $prints = [];
    foreach (array_column($tables, 'name') as $table) {
        $prints[$table] = (string) DB::scalar("SELECT count(*) || ':' || coalesce(md5(string_agg(row, '|' ORDER BY row)), '')
            FROM (SELECT (to_jsonb(t) - 'lock_seq')::text AS row FROM \"{$table}\" t) rows");
    }

    return $prints;
}

/** @return list<string> the tables that are not as they were */
function wp11w12_changed(array $before, array $after): array
{
    return array_keys(array_diff_assoc($after, $before));
}

it('names every job of the doctors that the schedule starts', function (): void {
    $jobs = array_filter(array_map(fn ($event): string => (string) $event->description, app(Schedule::class)->events()),
        fn (string $name): bool => str_starts_with($name, 'App\\Modules\\Doctors\\Jobs\\'));

    expect(collect($jobs)->sort()->values()->all())->toBe(collect(WP11W12_SCHEDULED)->sort()->values()->all());
});

it('changes something the first time and nothing the second time', function (string $job, array $written): void {
    $planned = wp11w12_world();
    $run = function () use ($job, $planned): void {
        app()->call([$job === ReconcileDoctorSlotsJob::class ? new $job($planned) : new $job, 'handle']);
    };
    $start = wp11w12_database();
    $run();
    $once = wp11w12_database();

    expect(array_values(array_intersect($written, wp11w12_changed($start, $once))))->toBe($written);

    $run();
    expect(wp11w12_changed($once, wp11w12_database()))->toBe([]);

    // And a minute later, as after a worker that stopped in the middle: only a time of the run itself may move.
    $this->clock->set(DhakaTime::fromDhaka('2027-01-15 12:01:00'));
    $run();
    expect(array_values(array_diff(wp11w12_changed($once, wp11w12_database()), ['doctor_calendars'])))->toBe([]);
})->with([
    'the free times of the night' => [GenerateSlotsJob::class, ['doctor_calendars', 'slots']],
    'the old free times' => [PruneSlotsJob::class, ['slots']],
    'the drafts nobody finished' => [PruneDoctorDraftsJob::class, ['deletion_logs', 'doctor_credentials', 'doctors', 'users']],
    'the rejected applications' => [PruneRejectedApplicationsJob::class, ['deletion_logs', 'doctor_credentials', 'doctors', 'users']],
    'the documents that ended' => [ExpireCredentialsJob::class, ['audit_logs', 'doctor_credentials', 'doctors']],
    'the reminders' => [WarnCredentialsJob::class, ['doctor_credentials', 'notifications']],
    'the duty roster' => [ShiftTickJob::class, ['audit_logs', 'duty_shift_members', 'duty_shifts']],
    'the free times of one doctor' => [ReconcileDoctorSlotsJob::class, ['doctor_calendars', 'slots']],
]);
