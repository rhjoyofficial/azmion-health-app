<?php

declare(strict_types=1);

use App\Modules\Calls\Models\CallMessage;
use Illuminate\Support\Facades\DB;

/*
 * call_messages is append-only, with one door (migration 2026_12_30_016100): while the reset of sample data has its flag on, a line beside
 * a consult of a SAMPLE person may be deleted, or that consult, its booking and its doctor could never go. The trigger asks the row itself.
 */

const CALL16_DOOR = '2026_12_30_016100_add_sample_door_to_call_messages';

function door16_line(bool $isSample, bool $isSampleDoctor = false): string
{
    $line = CallMessage::factory()->create();
    $consult = DB::table('consults')->where('id', $line->consult_id)->first(['person_id', 'doctor_id']);
    DB::table('persons')->where('id', $consult->person_id)->update(['is_sample' => $isSample]);
    DB::table('doctors')->where('id', $consult->doctor_id)->update(['is_sample' => $isSampleDoctor]);

    return $line->id;
}

/** Runs $write with the flag the reset sets; what is refused is rolled back, and the flag with it. */
function door16_open(Closure $write, string $value = 'on'): mixed
{
    return DB::transaction(function () use ($write, $value): mixed {
        DB::select("SELECT set_config('dorodi.sample_reset', ?, true)", [$value]);
        $answer = $write();
        DB::select("SELECT set_config('dorodi.sample_reset', '', true)");

        return $answer;
    });
}

it('lets a line beside a consult of a sample person go while the reset runs, and only then', function (): void {
    $id = door16_line(isSample: true);
    $delete = fn (): int => DB::table('call_messages')->where('id', $id)->delete();
    schemaRefuses($delete, 'append-only table call_messages: DELETE refused');
    schemaRefuses(fn () => door16_open($delete, 'yes'), 'append-only table call_messages: DELETE refused');

    expect(door16_open($delete))->toBe(1);
});

it('keeps the line of a real person, also with a sample doctor, and takes none of them along with a sample one', function (): void {
    $real = door16_line(isSample: false, isSampleDoctor: true);
    $sample = door16_line(isSample: true);
    $no = 'append-only table call_messages: DELETE refused';
    schemaRefuses(fn () => door16_open(fn () => DB::table('call_messages')->where('id', $real)->delete()), $no);
    schemaRefuses(fn () => door16_open(fn () => DB::table('call_messages')->delete()), $no);

    expect(DB::table('call_messages')->orderBy('id')->pluck('id')->all())->toEqualCanonicalizing([$real, $sample]);
});

it('changes no line and never empties the table, also while the reset runs', function (): void {
    $id = door16_line(isSample: true);
    schemaRefuses(fn () => door16_open(fn () => DB::table('call_messages')->where('id', $id)->update(['sent_at' => '2027-01-01 00:00+00'])), 'append-only table call_messages: UPDATE refused');
    schemaRefuses(fn () => door16_open(fn () => DB::statement('TRUNCATE call_messages')), 'append-only table call_messages');
});

it('goes back to no door at all', function (): void {
    $id = door16_line(isSample: true);
    $migration = require database_path('migrations/'.CALL16_DOOR.'.php');
    $migration->down();
    schemaRefuses(fn () => door16_open(fn () => DB::table('call_messages')->where('id', $id)->delete()), 'append-only table call_messages: DELETE refused');
    $migration->up();

    expect(door16_open(fn () => DB::table('call_messages')->where('id', $id)->delete()))->toBe(1);
});
