<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use App\Modules\DoctorPortal\Models\ConsultNote;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\Doctors\Models\Doctor;
use Carbon\CarbonImmutable;
use Database\Factories\DoctorPortal\ConsultNoteFactory;
use Illuminate\Support\Facades\DB;

/*
 * Migration 2026_12_30_019015 (plan-WP-19 decision 9): the note of a consult that the office closed for the doctor stays unsigned for ever,
 * and the version a page knows moves with every change.
 */

const WP19A_NOTES = 'database/migrations/2026_12_30_019015_notes_closed_unsigned.php';

function wp19aClosedUnsigned(): ConsultNote
{
    $note = ConsultNote::factory()->create();
    DB::table('consult_notes')->where('id', $note->id)->update(['closed_unsigned_at' => now()]);

    return $note->refresh();
}

describe('consult_notes.closed_unsigned_at', function (): void {
    it('is never signed, changed or deleted once the office has closed the consult', function (Closure $change): void {
        $note = wp19aClosedUnsigned();

        schemaRefuses(fn () => $change($note), 'closed without a signature');
    })->with([
        'signed' => [fn (ConsultNote $note) => $note->update(ConsultNoteFactory::signature($note))],
        'changed' => [fn (ConsultNote $note) => $note->update(['plan_enc' => 'Something else'])],
        'opened again' => [fn (ConsultNote $note) => DB::table('consult_notes')->where('id', $note->id)->update(['closed_unsigned_at' => null])],
        'deleted' => [fn (ConsultNote $note) => DB::table('consult_notes')->where('id', $note->id)->delete()],
    ]);

    it('is not born closed, and a signed note is not closed unsigned', function (): void {
        schemaRefuses(fn () => ConsultNote::factory()->create(['closed_unsigned_at' => CarbonImmutable::now()]), 'a note is created unsigned');
        $signed = ConsultNote::factory()->create();
        $signed->update(ConsultNoteFactory::signature($signed));
        schemaRefuses(fn () => DB::table('consult_notes')->where('id', $signed->id)->update(['closed_unsigned_at' => now()]), 'a signed note never changes');
        $open = ConsultNote::factory()->create();
        schemaRefuses(fn () => $open->update([...ConsultNoteFactory::signature($open), 'closed_unsigned_at' => CarbonImmutable::now()]), 'consult_notes_one_end_check');
    });

    it('keeps the rules of before for an open note', function (): void {
        $note = ConsultNote::factory()->create();

        schemaAccepts(fn () => $note->update(['plan_enc' => 'Rest']));
        schemaAccepts(fn () => $note->update(ConsultNoteFactory::signature($note)));
        schemaRefuses(fn () => $note->refresh()->update(['plan_enc' => 'Later']), 'a signed note never changes');
    });
});

it('moves the version of a note with every change', function (): void {
    expect(RowVersion::guards('consult_notes'))->toBeTrue();
});

it('goes back and comes again, and refuses to go back over a note that was closed unsigned', function (): void {
    $migration = require base_path(WP19A_NOTES);
    $migration->down();
    expect(DB::getSchemaBuilder()->hasColumn('consult_notes', 'closed_unsigned_at'))->toBeFalse()
        ->and(RowVersion::guards('consult_notes'))->toBeFalse();
    $before = ConsultNote::factory()->create();
    schemaAccepts(fn () => $before->update(ConsultNoteFactory::signature($before)));
    schemaRefuses(fn () => $before->refresh()->update(['plan_enc' => 'Later']), 'a signed note never changes');
    $migration->up();
    wp19aClosedUnsigned();

    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'closed without a signature');
});

/* Migrations 2026_12_30_019020 and 019025 (plan-WP-19 decisions 24 and 25). */

it('lets a chat go back to those that wait only when it belongs to nobody any more', function (): void {
    $doctor = Doctor::factory()->create();
    $chat = DoctorChat::factory()->create();
    schemaRefuses(fn () => $chat->fresh()?->update(['assigned_doctor_id' => $doctor->id]), 'doctor_chats_waiting_check');
    $chat->update(['status' => 'assigned', 'assigned_doctor_id' => $doctor->id, 'assigned_at' => CarbonImmutable::now()]);
    schemaRefuses(fn () => $chat->fresh()?->update(['status' => 'waiting']), 'doctor_chats_waiting_check');
    schemaAccepts(fn () => $chat->fresh()?->update(['status' => 'waiting', 'assigned_doctor_id' => null, 'assigned_at' => null]));
});

it('takes both steps back and makes them again', function (string $file, string $index): void {
    $exists = fn (): bool => DB::table('pg_indexes')->where('indexname', $index)->exists();
    $migration = require base_path("database/migrations/{$file}.php");
    $migration->down();
    expect($exists())->toBeFalse();
    $migration->up();

    expect($exists())->toBeTrue();
})->with([
    ['2026_12_30_019020_doctor_chat_claims', 'doctor_chats_claimed_shift_id_index'],
    ['2026_12_30_019025_doctor_numbers_indexes', 'consults_closed_ended_at_index'],
]);
