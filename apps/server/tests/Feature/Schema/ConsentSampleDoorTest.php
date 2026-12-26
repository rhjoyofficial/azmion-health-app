<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Calls\Models\Consult;
use Illuminate\Support\Facades\DB;

/*
 * consent_records is evidence and append-only. One door (migration 2026_12_24_012030): while the reset of sample data has its flag
 * on, the consent to a consult of a SAMPLE person may be deleted, or the sample consult, its booking and its doctor could never
 * go. Each of the three conditions is asked from the row itself. The door of the sample doctors and of the booking history is in
 * Wp11SchemaTest and Wp12SchemaTest.
 */

const WP12A_E_DOOR = '2026_12_24_012030_add_sample_door_to_consent_records';

/** A yes to a consult that has this status, named on the consult as the page does it. @return array{0: string, 1: string} [consult, consent record] */
function wp12a_e_yes(bool $samplePerson, bool $sampleDoctor = false, string $status = 'waiting'): array
{
    $consult = Consult::factory()->create(['status' => 'waiting']);
    DB::table('persons')->where('id', $consult->person_id)->update(['is_sample' => $samplePerson]);
    DB::table('doctors')->where('id', $consult->doctor_id)->update(['is_sample' => $sampleDoctor]);
    $record = ConsentRecord::factory()->create(['person_id' => $consult->person_id, 'context' => 'consult', 'consult_id' => $consult->id]);
    DB::table('consults')->where('id', $consult->id)->update(['consent_record_id' => $record->id]);
    foreach (match ($status) {
        'ended' => ['in_progress', 'ended'], default => []
    } as $step) {
        DB::table('consults')->where('id', $consult->id)->update(['status' => $step, 'started_at' => '2027-01-10 10:00+00']);
    }

    return [$consult->id, $record->id];
}

/** Runs $write with the flag the reset sets; what is refused is rolled back, and the flag with it. */
function wp12a_e_door(Closure $write, string $value = 'on'): mixed
{
    return DB::transaction(function () use ($write, $value): mixed {
        DB::select("SELECT set_config('dorodi.sample_reset', ?, true)", [$value]);
        $answer = $write();
        DB::select("SELECT set_config('dorodi.sample_reset', '', true)");

        return $answer;
    });
}

/** The consult and its consent in one statement: each names the other, and both links are RESTRICT. */
function wp12a_e_both(string $consultId): int
{
    return (int) DB::scalar('WITH consult AS (DELETE FROM consults WHERE id = ?::uuid RETURNING id), yes AS (DELETE FROM consent_records WHERE consult_id = ?::uuid RETURNING id)
        SELECT (SELECT count(*) FROM consult) + (SELECT count(*) FROM yes)', [$consultId, $consultId]);
}

it('lets the consent to a consult of a sample person go while the reset runs, together with the consult', function (string $status): void {
    [$consultId, $recordId] = wp12a_e_yes(samplePerson: true, status: $status);

    expect(wp12a_e_door(fn (): int => wp12a_e_both($consultId)))->toBe(2)
        ->and(DB::table('consent_records')->where('id', $recordId)->exists())->toBeFalse()
        ->and(DB::table('consults')->where('id', $consultId)->exists())->toBeFalse();
})->with(['waiting', 'ended']);

it('refuses it when one of the three conditions is missing', function (string $missing): void {
    [$consultId, $recordId] = wp12a_e_yes(samplePerson: $missing !== 'a sample person', sampleDoctor: $missing === 'a sample person');
    if ($missing === 'a consult') {
        $recordId = ConsentRecord::factory()->create(['person_id' => DB::table('consults')->where('id', $consultId)->value('person_id')])->id;
    }
    $delete = fn (): int => DB::table('consent_records')->where('id', $recordId)->delete();
    $no = 'append-only table consent_records: DELETE refused';

    match ($missing) {
        'the flag' => schemaRefuses($delete, $no),
        'the right flag' => schemaRefuses(fn () => wp12a_e_door($delete, 'yes'), $no),
        default => schemaRefuses(fn () => wp12a_e_door($delete), $no),
    };
    expect(DB::table('consent_records')->where('id', $recordId)->exists())->toBeTrue();
})->with([
    'the flag', 'the right flag',
    // A real person who saw a sample doctor: their yes stays.
    'a sample person',
    // The consent at the sign-up names no consult.
    'a consult',
]);

it('never lets a row change or the table be emptied, whoever asks', function (): void {
    [, $recordId] = wp12a_e_yes(samplePerson: true);

    schemaRefuses(fn () => wp12a_e_door(fn (): int => DB::table('consent_records')->where('id', $recordId)->update(['action' => 'withdrawn'])), 'append-only table consent_records: UPDATE refused');
    // A table with a check that still waits cannot be emptied at all, and that is not the answer asked for here.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    schemaRefuses(fn () => wp12a_e_door(fn (): bool => DB::statement('TRUNCATE consent_records CASCADE')), 'append-only table consent_records: TRUNCATE refused');
});

it('has a guard of its own, and the shared one is back on the way down', function (): void {
    $guards = fn (): array => DB::table('pg_trigger')->join('pg_proc', 'pg_proc.oid', '=', 'pg_trigger.tgfoid')
        ->whereRaw("tgrelid = 'consent_records'::regclass AND NOT tgisinternal AND tgname LIKE '%append_only' OR tgname = 'consent_records_no_truncate'")
        ->orderBy('tgname')->pluck('proname', 'tgname')->all();
    $users = fn (): int => DB::table('pg_trigger')->join('pg_proc', 'pg_proc.oid', '=', 'pg_trigger.tgfoid')->where('proname', 'consent_records_guard')->count();
    $new = ['consent_records_append_only' => 'consent_records_guard', 'consent_records_no_truncate' => 'core_refuse_change'];
    $migration = require database_path('migrations/'.WP12A_E_DOOR.'.php');

    expect($guards())->toBe($new)->and($users())->toBe(1);
    $migration->down();
    expect($guards())->toBe(['consent_records_append_only' => 'core_refuse_change', 'consent_records_no_truncate' => 'core_refuse_change'])
        ->and(DB::table('pg_proc')->where('proname', 'consent_records_guard')->exists())->toBeFalse();
    $migration->up();
    expect($guards())->toBe($new);
});
