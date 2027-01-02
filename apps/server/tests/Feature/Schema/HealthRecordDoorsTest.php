<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\LegalHold;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\HealthRecordFixtures;

/*
 * The one door for the end of a health record (migration 2026_12_31_025041). The database itself holds the floor of five years and the
 * legal hold, so a wrong setting or a program with a mistake cannot take a signed note.
 */

beforeEach(function (): void {
    HealthRecordFixtures::boot();
    $this->record = HealthRecordFixtures::whole();
});

/** @return array<string, array{string, string}> table, the way from a row to its person */
function w25d_tables(): array
{
    $consults = 'consult_id IN (SELECT id FROM consults WHERE person_id = ?)';

    return [
        'a signed note' => ['consult_notes', $consults],
        'a signed prescription' => ['prescription_versions', 'prescription_id IN (SELECT id FROM prescriptions WHERE person_id = ?)'],
        'a message to a doctor' => ['doctor_chat_messages', 'chat_id IN (SELECT id FROM doctor_chats WHERE person_id = ?)'],
        'a message in a call' => ['call_messages', $consults],
    ];
}

/** Deletes with this value of the flag; true when something went. */
function w25d_goes(string $table, string $whose, string $flag): bool
{
    // What hangs on a prescription is not asked here.
    foreach (['medication_reminders', 'prescription_starts', 'follow_up_plans', 'vault_item_pages', 'timeline_entries'] as $child) {
        DB::table($child)->delete();
    }
    HealthRecordFixtures::pastGuards(fn () => DB::table('vault_items')->update(['prescription_version_id' => null]));
    try {
        return DB::transaction(function () use ($table, $whose, $flag): bool {
            DB::select("SELECT set_config('dorodi.health_record_retention', ?, true)", [$flag]);
            $gone = DB::delete("DELETE FROM {$table} WHERE {$whose}", [test()->record['person']->id]);
            if ($table === 'prescription_versions') {
                DB::table('prescriptions')->where('person_id', test()->record['person']->id)->delete();
            }
            DB::select("SELECT set_config('dorodi.health_record_retention', '', true)");

            return $gone > 0;
        });
    } catch (QueryException $refused) {
        expect($refused->getMessage())->toMatch('/never deleted|DELETE refused/');

        return false;
    }
}

it('opens only for a transaction that says so, and only after five years', function (string $table, string $whose): void {
    expect(w25d_goes($table, $whose, 'on'))->toBeFalse();
    HealthRecordFixtures::older('4 years 364 days');
    expect(w25d_goes($table, $whose, 'on'))->toBeFalse();
    HealthRecordFixtures::older('2 days');
    expect(w25d_goes($table, $whose, ''))->toBeFalse()->and(w25d_goes($table, $whose, 'yes'))->toBeFalse()->and(w25d_goes($table, $whose, 'on'))->toBeTrue();
})->with(w25d_tables());

it('stays shut for somebody under a legal hold, on the person or on any of their consults', function (string $table, string $whose): void {
    HealthRecordFixtures::older('30 years');
    $hold = LegalHold::factory()->create(['person_id' => $this->record['person']->id]);
    expect(w25d_goes($table, $whose, 'on'))->toBeFalse();
    $hold->forceFill(['released_by' => $hold->placed_by, 'released_at' => now(), 'release_reason' => 'The court order was lifted'])->save();
    $second = LegalHold::factory()->onConsult($this->record['consult']->id)->create();
    expect(w25d_goes($table, $whose, 'on'))->toBeFalse();
    $second->forceFill(['released_by' => $second->placed_by, 'released_at' => now(), 'release_reason' => 'The court order was lifted'])->save();
    expect(w25d_goes($table, $whose, 'on'))->toBeTrue();
})->with(w25d_tables());

it('lets nobody change a signed word through the door: an old paper is emptied whole or not at all', function (): void {
    HealthRecordFixtures::older('30 years');
    $change = function (string $table, array $values): string {
        try {
            DB::transaction(function () use ($table, $values): void {
                DB::select("SELECT set_config('dorodi.health_record_retention', 'on', true)");
                DB::table($table)->update($values);
            });

            return 'changed';
        } catch (QueryException) {
            return 'refused';
        }
    };

    expect($change('consult_notes', ['plan_enc' => 'x']))->toBe('refused')
        ->and($change('doctor_chat_messages', ['body_enc' => 'x']))->toBe('refused')
        ->and($change('call_messages', ['body_enc' => 'x']))->toBe('refused')
        ->and($change('prescription_versions', ['diagnosis_enc' => 'x']))->toBe('refused')
        ->and($change('prescription_versions', ['diagnosis_enc' => 'x', 'emptied_at' => now()]))->toBe('refused')
        ->and($change('prescription_versions', ['signed_at' => now(), 'emptied_at' => now(), 'advice_bn' => null, 'pdf_file_id' => null, 'safety_facts_enc' => null, 'check_number_enc' => null]))->toBe('refused')
        // Of a line only what the patient wrote or proved is emptied; what was signed stays as it was signed.
        ->and($change('prescription_items', ['name_snapshot' => 'Another medicine']))->toBe('refused')
        ->and($change('prescription_items', ['duration_days' => 90, 'instructions_bn' => null, 'prior_evidence_vault_item_id' => null, 'prior_evidence_confirmed' => false]))->toBe('refused')
        ->and($change('prescription_items', ['instructions_bn' => 'x', 'own_words_agree' => true]))->toBe('refused')
        ->and($change('prescription_items', ['instructions_bn' => null, 'prior_evidence_vault_item_id' => null, 'prior_evidence_confirmed' => false]))->toBe('changed');
});
