<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Models\IncidentEvent;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Foundation\Models\EmergencyAccess;
use App\Modules\Support\Models\Complaint;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\IncidentFixtures;

/*
 * Migration 024015 (plan-WP-24, "Database first", decisions 15 and 16), straight on the database: what was reported never changes, the way
 * goes from step to step and each step has its line in the same transaction, nobody looks into their own case, and nothing is deleted
 * but through the door for the end of its years.
 */

const INC24 = '2026_12_31_024015_guard_incidents';

const INC24_STATES = ['reported', 'investigating', 'action_taken', 'closed'];

function inc24Staff(): User
{
    return User::factory()->kind('staff')->create();
}

/** What the end of the transaction asks, now. */
function inc24Commit(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

/** The consult of a doctor. @return array{Consult, User} */
function inc24Consult(array $values = []): array
{
    $doctor = Doctor::factory()->create();
    $person = Person::factory()->create();
    $consult = Consult::factory()->create(['booking_id' => Booking::factory()->instant()->create(['person_id' => $person->id, 'doctor_id' => $doctor->id])->id, 'person_id' => $person->id, 'doctor_id' => $doctor->id, ...$values]);

    return [$consult, User::query()->findOrFail($doctor->user_id)];
}

function inc24At(string $state, array $values = []): Incident
{
    $staff = inc24Staff();

    return match ($state) {
        'reported' => IncidentFixtures::reported($values),
        'investigating' => IncidentFixtures::taken($staff, $values),
        'action_taken' => IncidentFixtures::acted($staff, $values),
        'closed' => IncidentFixtures::closed($staff, $values),
        default => throw new LogicException($state),
    };
}

/** What a step to this state brings with it. */
function inc24Needs(string $to): array
{
    return ['status' => $to, 'updated_at' => DB::raw('now()'), 'closed_at' => $to === 'closed' ? DB::raw('now()') : null,
        ...($to === 'investigating' ? ['investigator_id' => inc24Staff()->id] : []), ...($to === 'action_taken' ? ['root_cause_enc' => 'sealed', 'actions_enc' => 'sealed'] : [])];
}

it('goes only from step to step, and back only from its end', function (string $from, string $to): void {
    $allowed = ['reported investigating', 'investigating action_taken', 'action_taken closed', 'closed investigating'];
    $incident = inc24At($from);
    $write = fn () => DB::table('incidents')->where('id', $incident->id)->update(inc24Needs($to));

    in_array("{$from} {$to}", $allowed, true) ? schemaAccepts($write) : schemaRefuses($write, "may not move from {$from} to {$to}");
})->with(function (): Generator {
    foreach (INC24_STATES as $from) {
        foreach (array_diff(INC24_STATES, [$from]) as $to) {
            yield "{$from} to {$to}" => [$from, $to];
        }
    }
});

it('starts as reported, without a finding', function (array $values): void {
    $values = array_map(fn (mixed $one): mixed => $one instanceof Closure ? $one() : $one, $values);
    schemaRefuses(fn () => Incident::factory()->create($values), 'a new one starts as reported');
})->with([
    'investigating' => [['status' => 'investigating', 'investigator_id' => fn () => inc24Staff()->id]],
    'closed' => [['status' => 'closed', 'closed_at' => '2027-01-01', 'root_cause_enc' => 'x', 'actions_enc' => 'x']],
    'with somebody who has it' => [['investigator_id' => fn () => inc24Staff()->id]],
    'with a cause' => [['root_cause_enc' => 'x']],
    'with an action' => [['actions_enc' => 'x']],
]);

it('never changes what was reported', function (string $column, Closure $value): void {
    $incident = inc24At('investigating', ['complaint_id' => Complaint::factory()->create()->id]);
    schemaRefuses(fn () => DB::table('incidents')->where('id', $incident->id)->update([$column => $value()]), 'what was reported never changes');
})->with([
    'number' => ['number', fn () => 'IN-2027-999999'],
    'reporter' => ['reported_by', fn () => inc24Staff()->id],
    'consult' => ['consult_id', fn () => Consult::factory()->create()->id],
    'person' => ['person_id', fn () => Person::factory()->create()->id],
    'shift' => ['duty_shift_id', fn () => DutyShift::factory()->create()->id],
    'complaint' => ['complaint_id', fn () => Complaint::factory()->create()->id],
    'no complaint' => ['complaint_id', fn () => null],
    'emergency access' => ['emergency_access_id', fn () => EmergencyAccess::factory()->create()->id],
    'words' => ['description_enc', fn () => 'others'],
    'kind' => ['category', fn () => 'other'],
    'time' => ['created_at', fn () => '2020-01-01'],
]);

/** One raise: the row and its line, as the program writes them. */
function inc24Raise(Incident $incident, string $from, string $to, ?string $note = 'sealed'): void
{
    DB::table('incidents')->where('id', $incident->id)->update(['severity' => $to]);
    IncidentEvent::factory()->create(['incident_id' => $incident->id, 'from_status' => $incident->status, 'to_status' => $incident->status, 'note_enc' => $note, 'from_severity' => $from, 'to_severity' => $to]);
    inc24Commit();
}

it('may turn out worse, never less bad, one line for each time', function (): void {
    $order = ['near_miss', 'low', 'moderate', 'severe', 'death'];
    foreach ($order as $i => $from) {
        foreach ($order as $j => $to) {
            $incident = inc24At($i % 2 === 0 ? 'investigating' : 'reported', ['severity' => $from]);
            match (true) {
                $j > $i => schemaAccepts(fn () => inc24Raise($incident, $from, $to)),
                $j < $i => schemaRefuses(fn () => inc24Raise($incident, $from, $to), 'may only turn out worse'),
                default => null,
            };
        }
    }
});

it('turns out worse only with its own line, which says from where, to what and why', function (): void {
    $incident = inc24At('investigating', ['severity' => 'moderate']);
    schemaRefuses(function () use ($incident): void {
        DB::table('incidents')->where('id', $incident->id)->update(['severity' => 'death']);
        inc24Commit();
    }, 'changed without its line');
    schemaRefuses(fn () => inc24Raise($incident, 'low', 'death'), 'changed without its line');
    schemaRefuses(fn () => inc24Raise($incident, 'moderate', 'death', null), 'incident_events_severity_check');
    // A line that claims what did not happen.
    schemaRefuses(function () use ($incident): void {
        IncidentEvent::factory()->create(['incident_id' => $incident->id, 'from_status' => 'investigating', 'to_status' => 'investigating', 'note_enc' => 'sealed', 'from_severity' => 'moderate', 'to_severity' => 'severe']);
        inc24Commit();
    }, 'how bad it was is not what the last line says');
    schemaAccepts(fn () => inc24Raise($incident, 'moderate', 'severe'));
    // The line of the last time does not carry the next one.
    schemaRefuses(function () use ($incident): void {
        DB::table('incidents')->where('id', $incident->id)->update(['severity' => 'death']);
        inc24Commit();
    }, 'changed without its line');
    $closed = inc24At('closed', ['severity' => 'low']);
    schemaRefuses(fn () => inc24Raise($closed, 'low', 'death'), 'is closed');
});

it('takes patient and shift from the consult, and no other patient', function (): void {
    [$consult] = inc24Consult(['duty_shift_id' => DutyShift::factory()->create()->id]);

    expect(Incident::factory()->create(['consult_id' => $consult->id])->refresh()->only(['person_id', 'duty_shift_id']))->toBe(['person_id' => $consult->person_id, 'duty_shift_id' => $consult->duty_shift_id]);
    schemaRefuses(fn () => Incident::factory()->create(['consult_id' => $consult->id, 'person_id' => Person::factory()->create()->id]), 'not the patient of the consult');
});

it('writes cause and action only with the step that says them, and closes with both', function (): void {
    $incident = inc24At('investigating');
    $row = fn () => DB::table('incidents')->where('id', $incident->id);
    schemaRefuses(fn () => $row()->update(['root_cause_enc' => 'x', 'actions_enc' => 'x']), 'are written with the step that says them');
    schemaRefuses(fn () => $row()->update(['status' => 'action_taken', 'actions_enc' => 'x']), 'incidents_finding_check');
    schemaRefuses(fn () => $row()->update(['status' => 'action_taken', 'root_cause_enc' => 'x']), 'incidents_finding_check');
    schemaRefuses(fn () => $row()->update(['closed_at' => DB::raw('now()')]), 'incidents_open_check');

    $done = inc24At('action_taken');
    schemaRefuses(fn () => DB::table('incidents')->where('id', $done->id)->update(['status' => 'closed', 'closed_at' => DB::raw('now()'), 'actions_enc' => 'nicer words']), 'are written with the step that says them');
    schemaRefuses(fn () => DB::table('incidents')->where('id', $done->id)->update(['status' => 'closed']), 'incidents_closed_check');
});

it('is investigated by somebody, and handed on only while it is', function (): void {
    schemaRefuses(fn () => DB::table('incidents')->where('id', inc24At('reported')->id)->update(['status' => 'investigating']), 'needs somebody who investigates');
    schemaRefuses(fn () => DB::table('incidents')->where('id', inc24At('reported')->id)->update(['investigator_id' => inc24Staff()->id]), 'needs somebody who investigates');
    schemaRefuses(fn () => DB::table('incidents')->where('id', inc24At('investigating')->id)->update(['investigator_id' => null]), 'needs somebody who investigates');
    schemaRefuses(fn () => DB::table('incidents')->where('id', inc24At('closed')->id)->update(['investigator_id' => inc24Staff()->id]), 'needs somebody who investigates');
    schemaAccepts(fn () => DB::table('incidents')->where('id', inc24At('investigating')->id)->update(['investigator_id' => inc24Staff()->id]));
});

it('is not investigated by whoever it is about, with any login of the same phone', function (string $who, bool $isOther): void {
    [$consult, $doctor] = inc24Consult();
    $access = EmergencyAccess::factory()->create();
    [$values, $party] = match ($who) {
        'the doctor of the consult' => [['consult_id' => $consult->id], $doctor],
        'who opened the emergency access' => [['emergency_access_id' => $access->id], User::query()->findOrFail($access->user_id)],
        'the patient' => (function (): array {
            $patient = User::factory()->create();

            return [['person_id' => Person::factory()->create(['user_id' => $patient->id])->id], $patient];
        })(),
        'whom the complaint is about' => (function () use ($doctor, $consult): array {
            return [['complaint_id' => Complaint::factory()->create(['consult_id' => $consult->id])->id], $doctor];
        })(),
        default => throw new LogicException($who),
    };
    if ($isOther) {
        $phone = ['phone_enc' => '+8801712000997', 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801712000997')];
        $party->forceFill($phone)->save();
        $party = User::factory()->kind('staff')->create($phone);
    }
    $incident = IncidentFixtures::reported($values);

    schemaRefuses(fn () => DB::table('incidents')->where('id', $incident->id)->update(['status' => 'investigating', 'investigator_id' => $party->id]), 'nobody looks into their own case');
    schemaRefuses(fn () => IncidentEvent::factory()->create(['incident_id' => $incident->id, 'from_status' => 'reported', 'to_status' => 'reported', 'by_user_id' => $party->id]), 'nobody looks into their own case');
    schemaAccepts(fn () => DB::table('incidents')->where('id', $incident->id)->update(['status' => 'investigating', 'investigator_id' => inc24Staff()->id]));
})->with(['the doctor of the consult', 'who opened the emergency access', 'the patient', 'whom the complaint is about'])->with(['their login' => false, 'another login' => true]);

it('lets the doctor of a consult report it, with the first line', function (): void {
    [$consult, $doctor] = inc24Consult();
    schemaAccepts(fn () => IncidentFixtures::reported(['consult_id' => $consult->id, 'reported_by' => $doctor->id]));
});

it('refuses a change of its state or its investigator without a line of the same transaction', function (): void {
    $silent = Incident::factory()->create();
    schemaRefuses(fn () => inc24Commit(), 'is not what the last line says');
    IncidentEvent::factory()->create(['incident_id' => $silent->id, 'by_user_id' => $silent->reported_by]);
    schemaAccepts(fn () => inc24Commit());

    $incident = inc24At('investigating');
    schemaRefuses(function () use ($incident): void {
        DB::table('incidents')->where('id', $incident->id)->update(['investigator_id' => inc24Staff()->id]);
        inc24Commit();
    }, 'changed without its line');
    schemaRefuses(function () use ($incident): void {
        $incident->update(['status' => 'action_taken', 'root_cause_enc' => 'x', 'actions_enc' => 'x']);
        inc24Commit();
    }, 'is not what the last line says');
    schemaRefuses(function () use ($incident): void {
        IncidentEvent::factory()->create(['incident_id' => $incident->id, 'from_status' => 'investigating', 'to_status' => 'closed']);
        inc24Commit();
    }, 'is not what the last line says');
});

it('is one for each complaint and each emergency access', function (string $column, Closure $id): void {
    $id = $id();
    Incident::factory()->create([$column => $id]);
    schemaRefuses(fn () => Incident::factory()->create([$column => $id]), "incidents_{$column}_unique");
})->with(['complaint' => ['complaint_id', fn () => Complaint::factory()->create()->id], 'emergency access' => ['emergency_access_id', fn () => EmergencyAccess::factory()->create()->id]]);

it('is deleted only through the door for the end of its years, never young, open or held, and its lines with it', function (): void {
    $door = function (string $id, bool $isOpen = true): void {
        DB::transaction(function () use ($id, $isOpen): void {
            DB::select("SELECT set_config('dorodi.incident_retention', ?, true)", [$isOpen ? 'on' : '']);
            DB::table('incidents')->where('id', $id)->delete();
        });
    };
    $old = IncidentFixtures::closed(inc24Staff(), at: CarbonImmutable::now()->subYears(2));
    schemaRefuses(fn () => $door($old->id, false), 'rows leave only by retention');
    schemaRefuses(fn () => DB::table('incident_events')->where('incident_id', $old->id)->delete(), 'append-only table incident_events');
    schemaRefuses(fn () => $door(inc24At('closed')->id), 'closed less than a year ago');
    schemaRefuses(fn () => $door(inc24At('investigating')->id), 'closed less than a year ago');
    inc24Commit();
    schemaRefuses(fn () => DB::statement('TRUNCATE incidents CASCADE'), 'append-only table');

    $held = IncidentFixtures::closed(inc24Staff(), ['person_id' => ($person = Person::factory()->create())->id], CarbonImmutable::now()->subYears(2));
    LegalHold::factory()->create(['person_id' => $person->id]);
    schemaRefuses(fn () => $door($held->id), 'a legal hold stands on it');

    $door($old->id);
    expect(Incident::query()->whereKey($old->id)->exists())->toBeFalse()->and(DB::table('incident_events')->where('incident_id', $old->id)->count())->toBe(0);
});

it('moves its version with every change, and has the indexes of its questions', function (): void {
    $indexes = DB::table('pg_indexes')->whereIn('tablename', ['incidents', 'incident_events'])->pluck('indexdef', 'indexname')->all();
    expect(DB::table('pg_trigger')->where('tgname', 'zz_row_version')->whereRaw("tgrelid = 'incidents'::regclass")->exists())->toBeTrue()
        ->and($indexes['incidents_created_index'] ?? '')->toContain('(created_at DESC, id DESC)')
        ->and($indexes['incidents_duty_shift_index'] ?? '')->toContain('(duty_shift_id, created_at DESC, id DESC)')
        ->and($indexes['incident_events_incident_seq_index'] ?? '')->toContain('(incident_id, seq DESC)');
});

it('goes back, but not when an incident belongs to a complaint, and names it', function (): void {
    $migration = require database_path('migrations/'.INC24.'.php');
    $incident = Incident::factory()->create(['complaint_id' => Complaint::factory()->create()->id]);
    IncidentEvent::factory()->create(['incident_id' => $incident->id, 'by_user_id' => $incident->reported_by]);
    inc24Commit();
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, $incident->number);

    DB::statement('ALTER TABLE incidents DISABLE TRIGGER USER');
    DB::table('incidents')->where('id', $incident->id)->update(['complaint_id' => null]);
    DB::statement('ALTER TABLE incidents ENABLE TRIGGER USER');
    $migration->down();
    expect(DB::getSchemaBuilder()->hasColumn('incidents', 'complaint_id'))->toBeFalse()->and(DB::scalar("SELECT to_regclass('incident_number_seq')"))->not->toBeNull();
    schemaRefuses(fn () => DB::table('incident_events')->delete(), 'append-only table incident_events');

    $migration->up();
    expect(DB::getSchemaBuilder()->hasColumn('incidents', 'complaint_id'))->toBeTrue();
});
