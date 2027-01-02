<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Core\DataRights\Retention\Models\RetentionRun;
use App\Core\DataRights\Retention\RetentionNight;
use App\Core\DataRights\Retention\RetentionRules;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Calls\Models\CallQualityStat;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingAccessLog;
use App\Modules\Education\Models\HealthVideoEvent;
use App\Modules\Foundation\Models\BackupRun;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\FraudSignal;
use App\Modules\Foundation\Models\ServiceCheck;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplicationErasureFixtures;
use Tests\Support\HelperFixtures;
use Tests\Support\IncidentFixtures;

/*
 * Every rule that deletes after its time (plan-WP-25 decision 7): a row one day past its time goes, a row one day before it stays, and a
 * row of somebody under a legal hold stays. The guards of the append-only tables read the real clock, so what they let go is old for them too.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot('2027-06-01 20:00:00');
});

/** The rule in two nights: the first only counts. */
function w25r_nights(string $rule): RetentionRun
{
    foreach ([0, 24] as $hours) {
        test()->clock->advance("{$hours} hours");
        app()->forgetScopedInstances();
        $run = app(RetentionNight::class)->run($rule)[0]->refresh();
    }

    return $run;
}

function w25r_day(string $day): CarbonImmutable
{
    return CarbonImmutable::parse("{$day} 21:00:00", 'UTC');
}

function w25r_months(string $table, string ...$days): void
{
    foreach ($days as $day) {
        app(Partitions::class)->ensure($table, w25r_day($day), w25r_day($day));
    }
}

function w25r_message(Consult $consult, string $day): string
{
    return (string) CallMessage::factory()->create(['consult_id' => $consult->id, 'sent_at' => w25r_day($day)])->id;
}

/** A line about somebody, seen for the last time on this day, and decided then or on another day. */
function w25r_signal(string $type, string $of, string $seen, ?string $decided = null): string
{
    $at = w25r_day($decided ?? $seen);

    return (string) FraudSignal::factory()->create(['subject_type' => $type, 'subject_id' => $of, 'created_at' => w25r_day('2020-01-01'), 'last_at' => w25r_day($seen), 'status' => 'dismissed',
        'reviewed_by' => AccessFixtures::staff(['ADM'])->id, 'reviewed_at' => $at, 'decided_note' => 'One family on one phone', 'quiet_until' => $at->addDays(30)])->id;
}

/** A session of a health worker that the patient ended on this day. */
function w25r_help(User $worker, Person $person, string $day): string
{
    $at = w25r_day($day);

    return (string) HelperFixtures::session($worker, $person, ['status' => 'closed', 'created_at' => $at->subMinutes(10), 'expires_at' => $at->addHours(2), 'closed_at' => $at, 'closed_by' => 'patient'])->id;
}

/**
 * The second night is 2 June 2027, 20:00. Each maker gives a row of this day, for this patient (or this login).
 *
 * @return array<string, array{string, string, string, string, Closure(string, Person): string}> rule, table, a day that is over, one that is not, the maker
 */
function w25r_cases(): array
{
    return [
        'fraud signals: two years' => ['foundation.fraud_signals', 'fraud_signals', '2025-06-01', '2025-06-03',
            fn (string $day, Person $person): string => (string) w25r_signal('user', (string) $person->user_id, $day)],
        'fraud signals about a person' => ['foundation.fraud_signals', 'fraud_signals', '2025-06-01', '2025-06-03',
            fn (string $day, Person $person): string => (string) w25r_signal('person', $person->id, $day)],
        'an incident: five years after it was closed' => ['admin.incidents', 'incidents', '2022-06-01', '2022-06-03',
            fn (string $day, Person $person): string => (string) IncidentFixtures::closed(AccessFixtures::staff(['ML']), ['person_id' => $person->id], w25r_day($day))->id],
        'the help of a health worker: five years' => ['booking.assist_sessions', 'assist_sessions', '2022-06-01', '2022-06-03', fn (string $day, Person $person): string => w25r_help(HelperFixtures::worker(), $person, $day)],
        'the numbers of the line: a year' => ['calls.quality', 'call_quality_stats', '2026-06-01', '2026-06-03', function (string $day, Person $person): string {
            w25r_months('call_quality_stats', $day);
            $consult = Consult::factory()->create(['booking_id' => Booking::factory()->create(['person_id' => $person->id])->id]);

            return (string) CallQualityStat::factory()->create(['consult_id' => $consult->id, 'minute' => w25r_day($day)])->id;
        }],
        'who looked at a recording: five years' => ['calls.recording_views', 'recording_access_logs', '2022-06-01', '2022-06-03', function (string $day, Person $person): string {
            $consult = Consult::factory()->inProgress()->create(['booking_id' => Booking::factory()->create(['person_id' => $person->id])->id]);

            return (string) RecordingAccessLog::factory()->create(['recording_id' => Recording::factory()->create(['consult_id' => $consult->id])->id, 'started_at' => w25r_day($day)])->id;
        }],
    ];
}

it('takes what is past its time, keeps what is not, and keeps what is under a legal hold', function (string $rule, string $table, string $over, string $young, Closure $make): void {
    [$goes, $stays, $held] = Person::factory()->count(3)->create();
    LegalHold::factory()->create(['person_id' => $held->id]);
    $gone = $make($over, $goes);
    $left = [$make($young, $stays), $make($over, $held)];

    $run = w25r_nights($rule);
    expect($run->only(['status', 'due', 'held', 'deleted']))->toBe(['status' => 'done', 'due' => 1, 'held' => 1, 'deleted' => 1])
        ->and(DB::table($table)->pluck('id')->all())->toEqualCanonicalizing($left)
        ->and(DB::table($table)->where('id', $gone)->exists())->toBeFalse();
})->with(w25r_cases());

function w25r_view(string $day): string
{
    w25r_months('health_video_events', $day);

    return (string) HealthVideoEvent::factory()->create(['occurred_at' => w25r_day($day)])->id;
}

it('keeps what belongs to a login of staff or of a doctor while a patient with the same number is under a legal hold', function (string $rule, string $table, Closure $make): void {
    [$held, $free] = [AccessFixtures::staff(['OPS'], 'Rahima Khatun'), AccessFixtures::staff(['OPS'], 'Karim Ali')];
    $patient = ApplicationErasureFixtures::patientWithTheNumberOf($held);
    LegalHold::factory()->create(['person_id' => Person::query()->where('user_id', $patient->id)->sole()->id]);
    [$stays, $goes] = [$make($held), $make($free)];

    expect(w25r_nights($rule)->only(['status', 'due', 'held', 'deleted']))->toBe(['status' => 'done', 'due' => 1, 'held' => 1, 'deleted' => 1])
        ->and(DB::table($table)->where('id', $stays)->exists())->toBeTrue()->and(DB::table($table)->where('id', $goes)->exists())->toBeFalse();
})->with([
    'a device' => ['foundation.devices', 'device_sessions', fn (User $user): string => (string) DeviceSession::factory()->create(['user_id' => $user->id, 'created_at' => w25r_day('2024-01-01'), 'revoked_at' => w25r_day('2024-06-01')])->id],
    'the help of a health worker' => ['booking.assist_sessions', 'assist_sessions', fn (User $user): string => w25r_help($user, Person::factory()->create(), '2022-06-01')],
    'an incident they reported' => ['admin.incidents', 'incidents', fn (User $user): string => (string) IncidentFixtures::closed(AccessFixtures::staff(['ML']), ['reported_by' => $user->id], w25r_day('2022-06-01'))->id],
    'a sign of misuse' => ['foundation.fraud_signals', 'fraud_signals', fn (User $user): string => (string) w25r_signal('user', $user->id, '2024-06-01')],
    'a look at a recording' => ['calls.recording_views', 'recording_access_logs', fn (User $user): string => (string) RecordingAccessLog::factory()->create(['user_id' => $user->id,
        'recording_id' => Recording::factory()->create(['consult_id' => Consult::factory()->inProgress()->create()->id])->id, 'started_at' => w25r_day('2020-06-01')])->id],
]);

it('counts the years of a sign of misuse from the day it was last seen or decided, whichever is later, and takes none that nobody has decided', function (): void {
    $people = Person::factory()->count(5)->create()->pluck('id')->all();
    $goes = w25r_signal('person', $people[0], '2024-01-01', '2025-06-01');
    $stays = [
        'seen again last month' => w25r_signal('person', $people[1], '2027-05-01', '2024-01-01'),
        'decided late' => w25r_signal('person', $people[2], '2022-01-01', '2025-06-03'),
        'not decided' => (string) FraudSignal::factory()->create(['subject_type' => 'person', 'subject_id' => $people[3], 'created_at' => w25r_day('2022-01-01'), 'last_at' => w25r_day('2022-01-01')])->id,
    ];

    // What nobody has decided stays in the number of all, which the brake and the page of deletions show.
    expect(w25r_nights('foundation.fraud_signals')->only(['status', 'due', 'held', 'total', 'deleted']))->toBe(['status' => 'done', 'due' => 1, 'held' => 0, 'total' => 4, 'deleted' => 1])
        ->and(DB::table('fraud_signals')->pluck('id')->all())->toEqualCanonicalizing(array_values($stays))->not->toContain($goes);
});

it('ends no incident that is open, however old, and its lines go with it', function (): void {
    $lead = AccessFixtures::staff(['ML']);
    $goes = IncidentFixtures::closed($lead, [], w25r_day('2022-06-01'));
    $open = [IncidentFixtures::reported(['created_at' => w25r_day('2020-01-01')])->id, IncidentFixtures::step(IncidentFixtures::closed($lead, [], w25r_day('2021-01-01')), 'investigating', $lead, ['closed_at' => null, 'investigator_id' => $lead->id])->id];

    expect(w25r_nights('admin.incidents')->only(['status', 'due', 'held', 'total', 'deleted']))->toBe(['status' => 'done', 'due' => 1, 'held' => 0, 'total' => 3, 'deleted' => 1])
        ->and(DB::table('incidents')->pluck('id')->all())->toEqualCanonicalizing($open)->and(DB::table('incident_events')->where('incident_id', $goes->id)->count())->toBe(0)
        ->and(DB::table('deletion_logs')->where('data_type', 'incidents')->where('rule_key', 'retention.incidents.years')->pluck('record_id')->all())->toBe([$goes->id])
        ->and(w25r_nights('admin.incidents')->deleted)->toBe(0);
});

it('takes no session of a health worker that is still open', function (): void {
    $session = HelperFixtures::session(HelperFixtures::worker(), Person::factory()->create(), ['created_at' => w25r_day('2020-01-01'), 'expires_at' => w25r_day('2020-01-02')]);

    expect(w25r_nights('booking.assist_sessions')->only(['due', 'total']))->toBe(['due' => 0, 'total' => 1])->and($session->refresh()->status)->toBe('open');
});

it('takes the views of a video after a year; they lead to nobody, so none can be held and none is listed', function (): void {
    w25r_view('2026-06-01');
    $young = w25r_view('2026-06-03');

    expect(w25r_nights('education.video_views')->only(['status', 'due', 'held', 'deleted']))->toBe(['status' => 'done', 'due' => 1, 'held' => 0, 'deleted' => 1])
        ->and(DB::table('health_video_events')->pluck('id')->all())->toBe([$young])->and(DB::table('deletion_logs')->count())->toBe(0);
});

it('writes a line for each row that leads to a person, with its person', function (): void {
    $person = Person::factory()->create();
    $signal = w25r_cases()['fraud signals: two years'][4]('2025-01-01', $person);
    $view = w25r_cases()['who looked at a recording: five years'][4]('2021-01-01', $person);
    w25r_nights('foundation.fraud_signals');
    w25r_nights('calls.recording_views');

    expect(DB::table('deletion_logs')->orderBy('data_type')->get()->map(fn (object $line): array => [$line->data_type, $line->record_id, $line->person_id, $line->rule_key])->all())->toBe([
        ['fraud_signals', $signal, $person->id, 'retention.fraud_signals.years'],
        ['recording_access_logs', $view, $person->id, 'retention.recordings.years'],
    ]);
});

it('keeps the last good backup and the last good drill, however old they are', function (): void {
    $run = fn (string $kind, string $day, string $status = 'ok'): string => (string) BackupRun::factory()->create(['kind' => $kind, 'status' => $status, 'started_at' => w25r_day($day), 'finished_at' => w25r_day($day)])->id;
    $run('db_full', '2025-01-01');
    $run('db_full', '2025-01-02', 'failed');
    $left = [$run('db_full', '2025-02-01'), $run('db_full', '2025-02-02', 'failed'), $run('restore_drill', '2024-01-01'), $run('files_copy', '2026-06-03'), $run('files_copy', '2026-07-01')];

    expect(w25r_nights('foundation.backup_runs')->only(['status', 'due', 'deleted']))->toBe(['status' => 'done', 'due' => 2, 'deleted' => 2])
        ->and(BackupRun::query()->pluck('id')->all())->toEqualCanonicalizing($left);
});

it('takes the service checks after their days without a brake, and writes no line for each', function (): void {
    foreach (range(1, 12) as $minute) {
        ServiceCheck::factory()->create(['checked_at' => w25r_day('2027-05-01')->addMinutes($minute)]);
    }
    $young = ServiceCheck::factory()->create(['checked_at' => w25r_day('2027-05-04')]);

    expect(w25r_nights('foundation.service_checks')->only(['status', 'due', 'deleted']))->toBe(['status' => 'done', 'due' => 12, 'deleted' => 12])
        ->and(ServiceCheck::query()->pluck('id')->all())->toBe([$young->id])
        ->and(DB::table('deletion_logs')->count())->toBe(0);
});

it('has a brake on every rule but the service checks', function (): void {
    $free = array_keys(array_filter(app(RetentionRules::class)->all(), fn ($rule): bool => ! $rule->isBraked()));

    expect($free)->toBe(['foundation.service_checks'])->and(count(app(RetentionRules::class)->all()))->toBeGreaterThanOrEqual(8);
});

it('drops a month that is empty and over', function (): void {
    w25r_months('health_video_events', '2026-04-10', '2026-06-20');
    HealthVideoEvent::factory()->create(['occurred_at' => w25r_day('2026-04-10')]);
    w25r_nights('education.video_views');

    expect(DB::scalar("SELECT to_regclass('health_video_events_2026_04') IS NULL"))->toBeTrue()
        ->and(DB::scalar("SELECT to_regclass('health_video_events_2026_06') IS NULL"))->toBeFalse();
});

it('opens a guarded table for its own rule only, and never for a young row', function (string $table, string $flag, Closure $make, string $over, string $young): void {
    $person = Person::factory()->create();
    [$old, $new] = [$make($over, $person), $make($young, $person)];
    $delete = fn (string $id, string $value) => fn () => DB::transaction(function () use ($table, $flag, $id, $value): int {
        DB::select('SELECT set_config(?, ?, true)', [$flag, $value]);

        return DB::table($table)->where('id', $id)->delete();
    });

    schemaRefuses($delete($old, ''), "append-only table {$table}");
    schemaRefuses($delete($old, 'yes'), "append-only table {$table}");
    schemaRefuses($delete($new, 'on'), "append-only table {$table}");
    schemaRefuses(fn () => DB::transaction(function () use ($table, $flag, $old): void {
        DB::select("SELECT set_config(?, 'on', true)", [$flag]);
        DB::table($table)->where('id', $old)->update(['created_at' => '2020-01-01 00:00+00']);
    }), "append-only table {$table}");
    expect($delete($old, 'on')())->toBe(1);
})->with([
    'views of a video' => ['health_video_events', 'dorodi.video_events_retention', fn (string $day): string => w25r_view($day), '2026-06-01', '2090-01-05'],
    'views of a recording' => ['recording_access_logs', 'dorodi.recording_log_retention', w25r_cases()['who looked at a recording: five years'][4], '2020-06-01', '2090-01-05'],
    'messages of a call' => ['call_messages', 'dorodi.health_record_retention', function (string $day, Person $person): string {
        return w25r_message(Consult::factory()->inProgress()->create(['booking_id' => Booking::factory()->create(['person_id' => $person->id])->id]), $day);
    }, '2020-01-01', '2090-01-05'],
]);

it('keeps the messages of a patient under a hold also from the rule itself: the database asks once more', function (): void {
    $consult = Consult::factory()->inProgress()->create();
    $id = w25r_message($consult, '2020-01-01');
    LegalHold::factory()->create(['person_id' => $consult->person_id]);

    schemaRefuses(fn () => DB::transaction(function () use ($id): void {
        DB::select("SELECT set_config('dorodi.health_record_retention', 'on', true)");
        DB::table('call_messages')->where('id', $id)->delete();
    }), 'append-only table call_messages: DELETE refused');
});
