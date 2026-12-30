<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\Prescriptions\Models\MedicationReminder;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionChangeWatch;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionStart;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\DoseLine;
use App\Modules\Prescriptions\Support\DosePlan;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\PrescriptionVersionFactory;
use Illuminate\Support\Facades\DB;

/*
 * What the database itself holds about the patient's side of a prescription (plan-WP-17, migration 2026_12_30_017020): the watch over a
 * change, the first day, the days on which a reminder rings, a course of several steps, and one report after a consult.
 */

/** The lines of one signed version, each continuing the one before; the reminders are the test's. */
function signedCourse(array ...$lines): array
{
    $version = PrescriptionVersion::factory()->create();
    $made = [];
    foreach ($lines as $i => $line) {
        $made[] = PrescriptionItem::factory()->create([
            'version_id' => $version->id, 'sort' => $i + 1, 'continues_item_id' => $made === [] ? null : end($made)->id, ...$line,
        ]);
    }
    PrescriptionVersionFactory::sign($version);

    return $made;
}

/** The reminder of a line as DosePlan makes it, some of it wrong on purpose. */
function ringing(PrescriptionItem $item, string $begins, array $wrong = []): Closure
{
    return function () use ($item, $begins, $wrong): void {
        $plan = new DosePlan;
        $line = DoseLine::of($item);
        MedicationReminder::factory()->create([
            'prescription_item_id' => $item->id, 'times_local' => ['08:00'], 'starts_on' => $begins, 'ends_on' => $plan->lastDay($line, $begins),
            ...(array) $plan->reminder($line), ...$wrong,
        ]);
        // Checked here, and afterwards the test goes on as a transaction that has just begun.
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    };
}

const WEEKLY = ['schedule_kind' => 'weekly', 'week_days' => [1, 4], 'duration_days' => 14, 'times_total' => 4];

describe('the watch over a change', function (): void {
    it('has one row for the change and one for the cancel of the same paper', function (): void {
        $watch = PrescriptionChangeWatch::factory()->create();

        schemaRefuses(fn () => PrescriptionChangeWatch::factory()->create(['version_id' => $watch->version_id]), 'prescription_change_watch_version_what_unique');
        schemaAccepts(fn () => PrescriptionChangeWatch::factory()->create(['version_id' => $watch->version_id, 'what' => 'cancelled']));
        schemaRefuses(fn () => PrescriptionChangeWatch::factory()->create(['what' => 'read']), 'prescription_change_watch_what_check');
    });

    it('knows who opened it whenever it knows when', function (): void {
        $watch = PrescriptionChangeWatch::factory()->create();

        schemaRefuses(fn () => $watch->fresh()?->update(['opened_at' => CarbonImmutable::now()]), 'prescription_change_watch_opened_check');
        schemaAccepts(fn () => $watch->fresh()?->update(['opened_at' => CarbonImmutable::now(), 'opened_by' => User::factory()->create()->id]));
    });
});

it('has one first day for a paper', function (): void {
    $start = PrescriptionStart::factory()->create();

    schemaRefuses(fn () => PrescriptionStart::factory()->create(['version_id' => $start->version_id]), 'prescription_starts_version_unique');
});

it('takes one report after a consult, and as many other chats as there are', function (): void {
    $chat = DoctorChat::factory()->reportFollowup()->create();
    $again = ['consult_id' => $chat->consult_id, 'person_id' => $chat->person_id];

    schemaRefuses(fn () => DoctorChat::factory()->create(['origin' => 'report_followup', ...$again]), 'doctor_chats_one_report_per_consult');
    schemaAccepts(fn () => DoctorChat::factory()->create(['origin' => 'ai_helper', ...$again]));
});

describe('a reminder and its line', function (): void {
    it('takes the reminder of each kind that rings', function (array $line): void {
        [$item] = signedCourse($line);
        schemaAccepts(ringing($item, '2027-01-01'));
    })->with([
        'every day' => [[]],
        'before food' => [['timing_kind' => 'before_food', 'timing_minutes' => 30]],
        'every second day' => [['schedule_kind' => 'every_days', 'step_days' => 2, 'duration_days' => 30, 'times_total' => 15]],
        'weekly' => [WEEKLY],
        'monthly' => [['schedule_kind' => 'monthly', 'month_day' => 5, 'duration_days' => 90, 'times_total' => 3]],
        'every 8 hours' => [['schedule_kind' => 'every_hours', 'every_hours' => 8, 'dose_amount' => 1, 'dose_morning' => null, 'dose_noon' => null, 'dose_night' => null]],
        'every 48 hours' => [['schedule_kind' => 'every_hours', 'every_hours' => 48, 'dose_amount' => 1, 'dose_morning' => null, 'dose_noon' => null, 'dose_night' => null, 'duration_days' => 6]],
    ]);

    it('refuses another pattern or another last day than the line has', function (array $line, array $wrong, string $message): void {
        [$item] = signedCourse($line);
        schemaRefuses(ringing($item, '2027-01-01', $wrong), $message);
    })->with([
        'a weekly medicine every day' => [WEEKLY, ['week_days' => null], 'another pattern than its line'],
        'on another day of the week' => [WEEKLY, ['week_days' => [1, 5]], 'another pattern than its line'],
        'every day instead of every second' => [['schedule_kind' => 'every_days', 'step_days' => 2, 'duration_days' => 30, 'times_total' => 15], ['step_days' => 1], 'another pattern than its line'],
        'without the minutes before food' => [['timing_kind' => 'before_food', 'timing_minutes' => 30], ['minutes_before' => 0], 'another pattern than its line'],
        'a day too long' => [[], ['ends_on' => '2027-01-06'], 'does not end on the day of the last time'],
        'a week too long' => [WEEKLY, ['ends_on' => '2027-01-21'], 'does not end on the day of the last time'],
    ]);

    it('refuses a reminder for what nothing rings for', function (array $line): void {
        [$item] = signedCourse(['dose_morning' => null, 'dose_noon' => null, 'dose_night' => null, 'dose_amount' => 1, ...$line]);
        schemaRefuses(ringing($item, '2027-01-01', ['ends_on' => '2027-01-05']), 'nothing rings for a line');
    })->with([
        'when needed' => [['schedule_kind' => 'as_needed', 'max_per_day' => 4]],
        'every 5 hours' => [['schedule_kind' => 'every_hours', 'every_hours' => 5]],
    ]);

    it('has at most one pattern and one row for a line', function (): void {
        [$item] = signedCourse(WEEKLY);
        schemaAccepts(ringing($item, '2027-01-01'));

        schemaRefuses(ringing($item, '2027-01-01'), 'medication_reminders_item_unique');
        schemaRefuses(fn () => MedicationReminder::factory()->create(['week_days' => [1], 'month_day' => 3]), 'medication_reminders_pattern_check');
        schemaRefuses(fn () => MedicationReminder::factory()->create(['week_days' => [1, 1]]), 'medication_reminders_week_days_check');
        schemaRefuses(fn () => MedicationReminder::factory()->create(['month_day' => 29]), 'medication_reminders_month_day_check');
    });

    it('rings for nothing that is replaced or cancelled', function (): void {
        [$item] = signedCourse([]);
        schemaAccepts(ringing($item, '2027-01-01'));
        $version = PrescriptionVersion::query()->findOrFail($item->version_id);
        MedicationReminder::query()->update(['is_active' => false]);
        $version->update(['status' => 'cancelled', 'cancel_reason' => 'Wrong patient', 'cancelled_at' => CarbonImmutable::now(), 'cancelled_by' => User::factory()->create()->id]);
        Prescription::query()->whereKey($version->prescription_id)->update(['status' => 'cancelled']);

        schemaRefuses(function (): void {
            MedicationReminder::query()->update(['is_active' => true]);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        }, 'nothing may ring for it');
    });
});

describe('a course of several steps', function (): void {
    it('begins each step on the day after the one before, and moves only as a whole', function (): void {
        [$four, $two, $one] = signedCourse(['dose_morning' => 4], ['dose_morning' => 2], ['dose_morning' => 1]);
        schemaAccepts(ringing($four, '2027-01-01'));
        schemaRefuses(ringing($two, '2027-01-05'), 'begins on the day after it');
        schemaRefuses(ringing($two, '2027-01-07'), 'begins on the day after it');
        schemaAccepts(ringing($two, '2027-01-06'));
        schemaAccepts(ringing($one, '2027-01-11'));

        $move = fn (array $lines) => function () use ($lines): void {
            foreach ($lines as $item) {
                DB::update('UPDATE medication_reminders SET starts_on = starts_on + 2, ends_on = ends_on + 2 WHERE prescription_item_id = ?', [$item->id]);
            }
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        };
        // The check runs at the end: in between the steps may stand apart.
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        schemaRefuses($move([$four]), 'begins on the day after it');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        schemaRefuses($move([$one]), 'begins on the day after it');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        schemaAccepts($move([$four, $two, $one]));
    });

    it('begins the step behind a weekly one on the day after its last time', function (): void {
        [$first, $second] = signedCourse(WEEKLY, [...WEEKLY, 'dose_morning' => 2]);
        // Friday 1 January: Mondays 4 and 11, Thursdays 7 and 14.
        schemaAccepts(ringing($first, '2027-01-01'));
        schemaRefuses(ringing($second, '2027-01-14'), 'begins on the day after it');
        schemaAccepts(ringing($second, '2027-01-15'));
    });
});

it('comes to the same days as the program, from every first day of a year', function (array $fields): void {
    $plan = new DosePlan;
    $line = DoseLine::fromFields(['kind' => 'marks', 'unit' => 'tablet', 'morning' => '1', 'noon' => '0', 'night' => '0', ...$fields]);
    $pattern = $plan->reminder($line) ?? [];
    $rows = DB::select(<<<'SQL'
        WITH p AS (SELECT ?::smallint AS step, ?::smallint[] AS week, ?::smallint AS mday, ?::int AS times, ?::int AS days),
        f AS (SELECT d::date AS first, medication_reminder_last_day(d::date, step, week, mday, times, days) AS last
            FROM p, generate_series('2027-01-01'::date, '2027-12-31'::date, interval '1 day') d)
        SELECT f.first::text, (SELECT string_agg(g::date::text, ',' ORDER BY g) FROM p, generate_series(f.first - 3, f.last + 40, interval '1 day') g
            WHERE medication_reminder_rings_on(f.first, f.last, step, week, mday, g::date)) AS days
        FROM f ORDER BY f.first
        SQL, [$pattern['step_days'], $line->weekDays === null ? null : '{'.implode(',', $line->weekDays).'}', $line->monthDay, $line->times, $line->days]);

    expect($rows)->toHaveCount(365);
    foreach ($rows as $row) {
        expect($row->days)->toBe(implode(',', $plan->days($line, $row->first)));
    }
})->with([
    'every day' => [['days' => 5]],
    'every third day' => [['kind' => 'every_days', 'step_days' => 3, 'days' => 30, 'times' => 10]],
    'weekly on two days' => [['kind' => 'weekly', 'week_days' => [1, 4], 'days' => 28, 'times' => 8]],
    'on the 28th, over February' => [['kind' => 'monthly', 'month_day' => 28, 'days' => 60, 'times' => 2]],
    'every 72 hours' => [['kind' => 'every_hours', 'morning' => null, 'noon' => null, 'night' => null, 'amount' => '1', 'every_hours' => 72, 'days' => 10]],
]);

it('does not go back while there is a prescription', function (): void {
    PrescriptionVersion::factory()->create();

    schemaRefuses(fn () => (require database_path('migrations/2026_12_30_017020_prescription_patient_side.php'))->down(), 'the way back would lose');
});

it('goes back and up again when there is none', function (): void {
    $migration = require database_path('migrations/2026_12_30_017020_prescription_patient_side.php');
    $columns = fn (): int => (int) DB::scalar("SELECT count(*) FROM information_schema.columns WHERE table_name = 'medication_reminders'");
    $now = $columns();

    schemaAccepts(fn () => $migration->down());
    expect($columns())->toBe($now - 4)->and(DB::scalar("SELECT to_regclass('prescription_change_watch')"))->toBeNull()
        ->and(DB::scalar("SELECT count(*) FROM pg_proc WHERE proname LIKE 'medication_reminder%'"))->toBe(0);
    schemaAccepts(fn () => $migration->up());
    expect($columns())->toBe($now);
});
