<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\Medicine;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionPrivateConflict;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Models\PrescriptionWarning;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\IngredientFactory;
use Database\Factories\Prescriptions\PrescriptionVersionFactory;
use Illuminate\Support\Facades\DB;

/*
 * What the database itself holds about writing, signing and closing (plan-WP-17, migration 2026_12_29_017010). The signing trigger is
 * the net under the program: it must refuse even when the code forgets to look.
 */

/** A draft with one line of these contents: of the list, or typed. */
function draftOf(array $contents, array $item = []): PrescriptionVersion
{
    $version = PrescriptionVersion::factory()->create();
    PrescriptionItem::factory()->create(['version_id' => $version->id, 'generic_snapshot' => implode(' + ', $contents), ...$item]);

    return $version;
}

function trySign(PrescriptionVersion $version, array $over = []): void
{
    DB::table('prescription_versions')->where('id', $version->id)->update(rawVersion([...PrescriptionVersionFactory::signature($version), ...$over]));
}

/** The values as the model would write them. */
function rawVersion(array $values): array
{
    return (new PrescriptionVersion)->forceFill($values)->getAttributes();
}

/** A line of a draft, in the raw, so that every wrong shape reaches the database. */
function rawLine(string $versionId, array $fields): void
{
    DB::table('prescription_items')->insert([
        'version_id' => $versionId, 'name_snapshot' => 'A', 'dose' => 'x', 'route' => 'oral', 'list_tag_snapshot' => 'O', 'sort' => 1,
        'schedule_kind' => 'marks', 'dose_unit' => 'tablet', ...$fields,
    ]);
}

const MORNING = ['dose_morning' => 1, 'dose_noon' => 0, 'dose_night' => 0];

describe('one prescription per consult, one label', function (): void {
    it('keeps one living prescription per consult and lets a new one follow a cancelled one', function (): void {
        $version = PrescriptionVersion::factory()->signed()->create();
        $first = Prescription::query()->findOrFail($version->prescription_id);
        schemaRefuses(fn () => Prescription::factory()->create(['consult_id' => $first->consult_id]), 'prescriptions_one_live_per_consult');

        schemaAccepts(function () use ($first, $version): void {
            $version->fresh()?->update(['status' => 'cancelled', 'cancel_reason' => 'Wrong patient', 'cancelled_at' => CarbonImmutable::now(), 'cancelled_by' => User::factory()->create()->id]);
            $first->update(['status' => 'cancelled']);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        });
        schemaAccepts(fn () => Prescription::factory()->create(['consult_id' => $first->consult_id]));
    });

    it('refuses a label that says something else than the current version', function (): void {
        $version = PrescriptionVersion::factory()->signed()->create();
        $label = fn (string $status) => function () use ($version, $status): void {
            DB::table('prescriptions')->where('id', $version->prescription_id)->update(['status' => $status]);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        };

        schemaAccepts($label('signed'));
        schemaRefuses($label('cancelled'), 'do not agree');
        schemaRefuses($label('draft'), 'do not agree');
        schemaRefuses(function () use ($version): void {
            $version->fresh()?->update(['status' => 'cancelled', 'cancel_reason' => 'x', 'cancelled_at' => CarbonImmutable::now(), 'cancelled_by' => User::factory()->create()->id]);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        }, 'do not agree');
    });

    it('takes a number only in its form', function (string $number, bool $good): void {
        $write = fn () => Prescription::factory()->create(['number' => $number]);
        $good ? schemaAccepts($write) : schemaRefuses($write, 'prescriptions_number_form_check');
    })->with([['RX-2027-000001', true], ['DORODI-2027-1234567', true], ['RX-2027-00001', false], ['rx-2027-000001', false], ['R-2027-000001', false], ['17', false], ["RX-2027-000001\n", false]]);

    it('counts on without holding anybody up', function (): void {
        $next = fn (): int => (int) DB::selectOne("SELECT nextval('prescription_number_seq') AS n")->n;

        expect($next() + 1)->toBe($next());
    });

    it('lets the counter go with its table, or a database could not be made anew', function (): void {
        expect(DB::scalar("SELECT pg_get_serial_sequence('prescriptions', 'number')"))->toBe('public.prescription_number_seq');
    });
});

describe('how a medicine is taken', function (): void {
    it('refuses a line whose kind does not have these fields', function (array $fields, string $constraint): void {
        $version = PrescriptionVersion::factory()->create();
        schemaRefuses(fn () => rawLine($version->id, $fields), $constraint);
    })->with([
        'nothing at all' => [['dose_morning' => 0, 'dose_noon' => 0, 'dose_night' => 0, 'duration_days' => 5], 'prescription_items_shape_check'],
        'no end' => [MORNING, 'prescription_items_how_long_check'],
        'two ends' => [[...MORNING, 'duration_days' => 5, 'until_next_visit' => true], 'prescription_items_how_long_check'],
        'weekly, a third of a tablet' => [['schedule_kind' => 'weekly', 'dose_morning' => 0.3, 'dose_noon' => 0, 'dose_night' => 0, 'week_days' => '{5}', 'duration_days' => 28, 'times_total' => 4], 'prescription_items_steps_check'],
        'weekly without a day' => [[...MORNING, 'schedule_kind' => 'weekly', 'duration_days' => 28, 'times_total' => 4], 'prescription_items_shape_check'],
        'weekly, one day twice' => [[...MORNING, 'schedule_kind' => 'weekly', 'week_days' => '{5,5}', 'duration_days' => 28, 'times_total' => 8], 'prescription_items_shape_check'],
        'weekly, an eighth day' => [[...MORNING, 'schedule_kind' => 'weekly', 'week_days' => '{8}', 'duration_days' => 28, 'times_total' => 4], 'prescription_items_shape_check'],
        'weekly, a hole' => [[...MORNING, 'schedule_kind' => 'weekly', 'week_days' => '{1,NULL}', 'duration_days' => 28, 'times_total' => 8], 'prescription_items_shape_check'],
        'weekly, wrong number of times' => [[...MORNING, 'schedule_kind' => 'weekly', 'week_days' => '{1,4}', 'duration_days' => 28, 'times_total' => 7], 'prescription_items_times_check'],
        'weekly, ten days' => [[...MORNING, 'schedule_kind' => 'weekly', 'week_days' => '{1}', 'duration_days' => 10, 'times_total' => 1], 'prescription_items_times_check'],
        'weekly without the number of times' => [[...MORNING, 'schedule_kind' => 'weekly', 'week_days' => '{1}', 'duration_days' => 28], 'prescription_items_times_check'],
        'every first day' => [[...MORNING, 'schedule_kind' => 'every_days', 'step_days' => 1, 'duration_days' => 30, 'times_total' => 30], 'prescription_items_shape_check'],
        'every second day, wrong number' => [[...MORNING, 'schedule_kind' => 'every_days', 'step_days' => 2, 'duration_days' => 30, 'times_total' => 30], 'prescription_items_times_check'],
        'monthly on the 31st' => [[...MORNING, 'schedule_kind' => 'monthly', 'month_day' => 31, 'duration_days' => 90, 'times_total' => 3], 'prescription_items_shape_check'],
        'daily with a day of the week' => [[...MORNING, 'week_days' => '{1}', 'duration_days' => 28], 'prescription_items_shape_check'],
        'every hour, far too much' => [['schedule_kind' => 'every_hours', 'dose_amount' => 999, 'every_hours' => 1, 'duration_days' => 5], 'prescription_items_top_check'],
        'every hours without hours' => [['schedule_kind' => 'every_hours', 'dose_amount' => 1, 'duration_days' => 5], 'prescription_items_shape_check'],
        'when needed without a highest number' => [['schedule_kind' => 'as_needed', 'dose_amount' => 1, 'duration_days' => 5], 'prescription_items_shape_check'],
        'when needed, at most less than one' => [['schedule_kind' => 'as_needed', 'dose_amount' => 2, 'max_per_day' => 1, 'duration_days' => 5], 'prescription_items_shape_check'],
        'once, for five days' => [['schedule_kind' => 'once', 'dose_amount' => 1, 'duration_days' => 5], 'prescription_items_how_long_check'],
        'half a capsule' => [['dose_unit' => 'capsule', 'dose_morning' => 0.5, 'dose_noon' => 0, 'dose_night' => 0, 'duration_days' => 5], 'prescription_items_steps_check'],
        'a unit nobody knows' => [[...MORNING, 'dose_unit' => 'spoon', 'duration_days' => 5], 'prescription_items_dose_unit_check'],
        'own words without the tick' => [[...MORNING, 'duration_days' => 5, 'instructions_bn' => 'x'], 'prescription_items_own_words_check'],
        'a typed brand with Bangla letters' => [[...MORNING, 'duration_days' => 5, 'name_snapshot' => 'নাপা'], 'prescription_items_typed_name_check'],
        'a typed brand with two blanks' => [[...MORNING, 'duration_days' => 5, 'name_snapshot' => 'NAPA  X'], 'prescription_items_typed_name_check'],
        'a line after itself' => [['id' => '01900000-0000-7000-8000-000000000001', 'continues_item_id' => '01900000-0000-7000-8000-000000000001', ...MORNING, 'duration_days' => 5], 'prescription_items_continues_check'],
    ]);

    it('takes every kind in its right shape', function (array $fields): void {
        $version = PrescriptionVersion::factory()->create();
        schemaAccepts(fn () => rawLine($version->id, $fields));
    })->with([
        'marks' => [['dose_morning' => 1, 'dose_noon' => 0, 'dose_night' => 0.5, 'duration_days' => 5]],
        'every second day' => [[...MORNING, 'schedule_kind' => 'every_days', 'step_days' => 2, 'duration_days' => 30, 'times_total' => 15]],
        'weekly' => [[...MORNING, 'schedule_kind' => 'weekly', 'week_days' => '{1,4}', 'duration_days' => 28, 'times_total' => 8]],
        'monthly' => [[...MORNING, 'schedule_kind' => 'monthly', 'month_day' => 5, 'duration_days' => 90, 'times_total' => 3]],
        'every eight hours' => [['schedule_kind' => 'every_hours', 'dose_amount' => 0.5, 'every_hours' => 8, 'duration_days' => 5]],
        'when needed' => [['schedule_kind' => 'as_needed', 'dose_amount' => 1, 'max_per_day' => 4, 'every_hours' => 6, 'duration_days' => 5]],
        'once' => [['schedule_kind' => 'once', 'dose_amount' => 1]],
        '200 ml' => [['dose_unit' => 'ml', 'dose_morning' => 200, 'dose_noon' => 0, 'dose_night' => 2.5, 'duration_days' => 5]],
        'until the next visit' => [[...MORNING, 'schedule_kind' => 'weekly', 'week_days' => '{1}', 'until_next_visit' => true]],
    ]);

    it('lets one line follow another only once', function (): void {
        $version = draftOf(['prednisolone']);
        $first = PrescriptionItem::query()->where('version_id', $version->id)->firstOrFail();
        PrescriptionItem::factory()->create(['version_id' => $version->id, 'sort' => 2, 'continues_item_id' => $first->id]);

        schemaRefuses(fn () => PrescriptionItem::factory()->create(['version_id' => $version->id, 'sort' => 3, 'continues_item_id' => $first->id]), 'prescription_items_continues_unique');
        $foreign = PrescriptionItem::factory()->create();
        schemaRefuses(fn () => PrescriptionItem::factory()->create(['version_id' => $version->id, 'sort' => 3, 'continues_item_id' => $foreign->id]), 'prescription_items_continues_foreign');
    });
});

describe('what the signing trigger refuses by itself', function (): void {
    it('signs an honest line, typed or from the list', function (): void {
        schemaAccepts(fn () => trySign(draftOf(['paracetamol'])));
        $medicine = Medicine::factory()->create();
        schemaAccepts(fn () => trySign(draftOf([], ['medicine_id' => $medicine->id])));
    });

    it('never signs a forbidden content, alone or inside a mixture', function (array $contents): void {
        schemaRefuses(fn () => trySign(draftOf($contents)), 'is never written by telemedicine');
    })->with([[['morphine']], [['paracetamol', 'codeine']]]);

    it('holds a line to the contents and the name of its medicine, both ways', function (): void {
        $mixture = Medicine::factory()->create(['brand_name' => 'Mixa', 'generic_name' => 'paracetamol + codeine']);
        $plain = Medicine::factory()->create(['brand_name' => 'Plaina']);
        $line = function (Medicine $medicine, array $contents, string $name): PrescriptionVersion {
            $version = PrescriptionVersion::factory()->create();
            $item = PrescriptionItem::factory()->create(['version_id' => $version->id, 'medicine_id' => $medicine->id, 'name_snapshot' => $name]);
            DB::table('prescription_item_ingredients')->where('item_id', $item->id)->delete();
            foreach (IngredientFactory::named(implode('+', $contents)) as $id) {
                DB::table('prescription_item_ingredients')->insert(['item_id' => $item->id, 'version_id' => $version->id, 'ingredient_id' => $id]);
            }

            return $version;
        };

        schemaRefuses(fn () => trySign($line($mixture, ['paracetamol'], 'MIXA')), 'MIXA does not match the medicine of the list');
        schemaRefuses(fn () => trySign($line($plain, ['paracetamol', 'ibuprofen'], 'PLAINA')), 'PLAINA does not match the medicine of the list');
        schemaRefuses(fn () => trySign($line($plain, ['paracetamol'], 'OTHER')), 'OTHER does not match the medicine of the list');
        schemaAccepts(fn () => trySign($line($plain, ['paracetamol'], 'PLAINA')));
    });

    it('compares a typed brand with every content, name and brand', function (string $brand, array $contents, ?string $message): void {
        Medicine::factory()->create(['brand_name' => 'Mixa Forte', 'generic_name' => 'paracetamol + codeine', 'is_active' => false]);
        Medicine::factory()->create(['brand_name' => 'Plaina']);
        Ingredient::factory()->create(['name' => 'insulin']);
        $write = fn () => trySign(draftOf($contents, ['name_snapshot' => $brand]));

        $message === null ? schemaAccepts($write) : schemaRefuses($write, $message);
    })->with([
        'a content' => ['DIAZEPAM 5', ['paracetamol'], 'carries the name of something else, diazepam'],
        'a content, the number glued to it' => ['DIAZEPAM5MG', ['paracetamol'], 'carries the name of something else, diazepam'],
        'another name of a content' => ['CODEINE-PHOSPHATE SYRUP', ['paracetamol'], 'carries the name of something else'],
        'a brand that left the list' => ['MIXA FORTE', ['paracetamol'], 'carries the name of something else, Mixa Forte'],
        'a brand of the list' => ['PLAINA', ['paracetamol'], 'is on the list, take it from there'],
        'a word inside its own content' => ['INSULIN GLARGINE PEN', ['insulin glargine'], null],
        'nothing' => ['BRANDX', ['paracetamol'], null],
    ]);

    it('refuses a line without a content and a prescription with nothing in it', function (): void {
        $version = PrescriptionVersion::factory()->create();
        rawLine($version->id, [...MORNING, 'duration_days' => 5]);
        schemaRefuses(fn () => trySign($version), 'A has no known content');
        schemaRefuses(fn () => trySign(PrescriptionVersion::factory()->create(['advice_bn' => null])), 'nothing to sign');
    });

    it('refuses a "then" that is none', function (): void {
        $second = function (array $line, string $contents = 'prednisolone', array $first = []): PrescriptionVersion {
            $version = draftOf(['prednisolone'], ['sort' => 2, ...$first]);
            $before = PrescriptionItem::query()->where('version_id', $version->id)->value('id');
            PrescriptionItem::factory()->create(['version_id' => $version->id, 'continues_item_id' => $before, 'generic_snapshot' => $contents, ...$line]);

            return $version;
        };

        schemaAccepts(fn () => trySign($second(['sort' => 3])));
        schemaRefuses(fn () => trySign($second(['sort' => 1])), 'does not continue the line before');
        schemaRefuses(fn () => trySign($second(['sort' => 3], 'ibuprofen')), 'does not continue the line before');
        schemaRefuses(fn () => trySign($second(['sort' => 3], first: ['duration_days' => null, 'until_next_visit' => true])), 'does not continue the line before');
    });

    it('asks the login, the doctor and its own clock', function (Closure $before, string $message): void {
        $version = draftOf(['paracetamol']);
        $signature = PrescriptionVersionFactory::signature($version);
        $over = $before($signature['signed_by_doctor_id'], $signature['signed_device_session_id']) ?? [];

        schemaRefuses(fn () => DB::table('prescription_versions')->where('id', $version->id)->update(rawVersion([...$signature, ...$over])), $message);
    })->with([
        'login ended' => [fn (string $doctor, string $login) => DB::table('device_sessions')->where('id', $login)->update(['ended_at' => CarbonImmutable::now()]) ? null : null, 'the login of this doctor has ended'],
        'login taken away' => [fn (string $doctor, string $login) => DB::table('device_sessions')->where('id', $login)->update(['revoked_at' => CarbonImmutable::now()]) ? null : null, 'the login of this doctor has ended'],
        'login of somebody else' => [fn (): array => ['signed_device_session_id' => DeviceSession::factory()->create()->id], 'the login of this doctor has ended'],
        'papers ran out yesterday' => [fn (string $doctor) => DB::table('doctors')->where('id', $doctor)->update(['credentials_valid_until' => DB::raw("(now() AT TIME ZONE 'Asia/Dhaka')::date - 1")]) ? null : null, 'this doctor may not practise today'],
        'suspended' => [fn (string $doctor) => DB::table('doctors')->where('id', $doctor)->update(['status' => 'suspended', 'is_bookable' => false]) ? null : null, 'this doctor may not practise today'],
        'dated back' => [fn (): array => ['signed_at' => new CarbonImmutable((string) DB::selectOne("SELECT now() - interval '10 minutes' AS at")->at)], 'a signature is not dated back'],
    ]);

    it('signs on the last day of the papers', function (): void {
        $version = draftOf(['paracetamol']);
        $doctor = Prescription::query()->whereKey($version->prescription_id)->value('doctor_id');
        DB::table('doctors')->where('id', $doctor)->update(['credentials_valid_until' => DB::raw("(now() AT TIME ZONE 'Asia/Dhaka')::date")]);

        schemaAccepts(fn () => trySign($version));
    });

    it('needs the facts, both parts, both hashes and the seal', function (string $column, mixed $value, string $constraint): void {
        schemaRefuses(fn () => trySign(draftOf(['paracetamol']), [$column => $value]), $constraint);
    })->with([
        ['safety_facts_enc', null, 'prescription_versions_facts_check'],
        ['patient_words_enc', null, 'prescription_versions_seal_check'],
        ['record_words_enc', null, 'prescription_versions_seal_check'],
        ['record_hash', null, 'prescription_versions_seal_check'],
        ['seal', null, 'prescription_versions_seal_check'],
        ['seal_key_id', null, 'prescription_versions_seal_check'],
        ['seal', str_repeat('x', 63), 'prescription_versions_seal_length_check'],
    ]);

    it('gives a cancelled prescription no new version and freezes who cancelled it', function (): void {
        $signed = PrescriptionVersionFactory::sign(draftOf(['paracetamol']));
        $change = PrescriptionVersion::factory()->create(['prescription_id' => $signed->prescription_id, 'version_no' => 2, 'amend_reason' => 'Dose']);
        $by = User::factory()->create()->id;
        schemaRefuses(fn () => $signed->fresh()?->update(['status' => 'cancelled', 'cancel_reason' => 'x']), 'prescription_versions_cancelled_check');
        $signed->fresh()?->update(['status' => 'cancelled', 'cancel_reason' => 'x', 'cancelled_at' => CarbonImmutable::now(), 'cancelled_by' => $by]);

        schemaRefuses(fn () => trySign($change), 'this prescription was cancelled, write a new one');
        schemaRefuses(fn () => $signed->fresh()?->update(['cancelled_by' => User::factory()->create()->id]), 'the cancel reason is written only with the cancel');
        schemaRefuses(function () use ($signed): void {
            DB::table('prescriptions')->where('id', $signed->prescription_id)->update(['status' => 'cancelled']);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        }, 'cancelled, but a change is still open');
    });
});

describe('contents of a line, warnings, private notes', function (): void {
    it('freezes the contents of a line with its version', function (): void {
        $version = PrescriptionVersionFactory::sign(draftOf(['paracetamol']));
        schemaRefuses(fn () => DB::table('prescription_item_ingredients')->where('version_id', $version->id)->delete(), 'its rows are frozen');
    });

    it('stores no warning unread, and none in the open', function (): void {
        $version = PrescriptionVersion::factory()->create();
        schemaRefuses(fn () => PrescriptionWarning::factory()->create(['version_id' => $version->id, 'acknowledged_by_doctor' => false]), 'prescription_warnings_read_check');
        schemaAccepts(fn () => PrescriptionWarning::factory()->create(['version_id' => $version->id, 'acknowledged_by_doctor' => false, 'severity' => 'info']));
        foreach (['duplicate', 'not_checked', 'words'] as $kind) {
            schemaAccepts(fn () => PrescriptionWarning::factory()->create(['version_id' => $version->id, 'kind' => $kind]));
        }
        $row = PrescriptionWarning::factory()->create(['version_id' => $version->id, 'detail_enc' => 'pregnant', 'severity' => 'serious', 'override_reason_enc' => 'asked']);
        expect(json_encode(DB::table('prescription_warnings')->where('id', $row->id)->first()))->not->toContain('pregnant')->not->toContain('asked')
            ->and($row->fresh()?->detail_enc)->toBe('pregnant');
    });

    it('keeps one private note per pair of lines, read by somebody', function (): void {
        $note = PrescriptionPrivateConflict::factory()->create();
        schemaRefuses(fn () => PrescriptionPrivateConflict::factory()->create(['item_id' => $note->item_id, 'hidden_item_id' => $note->hidden_item_id]), 'prescription_private_conflicts_unique');
        schemaRefuses(fn () => $note->fresh()?->update(['read_at' => CarbonImmutable::now()]), 'prescription_private_conflicts_read_check');
    });
});

describe('closing a consult', function (): void {
    function closedConsult(array $values): Consult
    {
        $consult = Consult::factory()->inProgress()->create();
        $consult->update(['status' => 'ended', 'ended_at' => CarbonImmutable::now()]);
        $consult->update(['status' => 'closed', 'closed_at' => CarbonImmutable::now(), 'closed_by' => User::factory()->create()->id, ...$values]);

        return $consult;
    }

    it('takes a reason instead of a checklist nobody did', function (array $values, ?string $constraint): void {
        $constraint === null ? schemaAccepts(fn () => closedConsult($values)) : schemaRefuses(fn () => closedConsult($values), $constraint);
    })->with([
        'signed, checklist done' => [['close_kind' => 'signed', 'checklist_done_at' => '2027-01-01 10:00:00+00'], null],
        'signed, a point open, with a reason' => [['close_kind' => 'signed', 'close_reason_enc' => 'x'], null],
        'signed, a point open, no reason' => [['close_kind' => 'signed'], 'consults_checklist_check'],
        'no prescription, no reason' => [['close_kind' => 'no_prescription', 'checklist_done_at' => '2027-01-01 10:00:00+00'], 'consults_close_reason_check'],
        'no prescription' => [['close_kind' => 'no_prescription', 'close_reason_enc' => 'x'], null],
        'unable, outcome enough' => [['close_kind' => 'unable_to_complete', 'close_reason_enc' => 'x', 'service_outcome' => 'enough'], 'consults_unable_check'],
        'unable, no outcome' => [['close_kind' => 'unable_to_complete', 'close_reason_enc' => 'x'], 'consults_unable_check'],
        'unable, not enough' => [['close_kind' => 'unable_to_complete', 'close_reason_enc' => 'x', 'service_outcome' => 'not_enough', 'service_outcome_note' => 'No sound'], null],
        'for a doctor' => [['close_kind' => 'unable_to_complete', 'close_reason_enc' => 'x', 'closed_for_doctor' => true], null],
        'for a doctor, as signed' => [['close_kind' => 'signed', 'close_reason_enc' => 'x', 'closed_for_doctor' => true], 'consults_for_doctor_check'],
        'by nobody' => [['close_kind' => 'signed', 'close_reason_enc' => 'x', 'closed_by' => null], 'consults_closed_by_check'],
    ]);

    it('signs after "no prescription", never when the money goes back', function (array $values, bool $may): void {
        $version = draftOf(['paracetamol']);
        $consult = Consult::query()->findOrFail(Prescription::query()->whereKey($version->prescription_id)->value('consult_id'));
        $consult->update(['status' => 'ended', 'ended_at' => CarbonImmutable::now()]);
        $consult->update(['status' => 'closed', 'closed_at' => CarbonImmutable::now(), 'closed_by' => User::factory()->create()->id, 'close_reason_enc' => 'x', ...$values]);

        $may ? schemaAccepts(fn () => trySign($version)) : schemaRefuses(fn () => trySign($version), 'this consult was closed and the money goes back');
    })->with([
        [['close_kind' => 'no_prescription'], true],
        [['close_kind' => 'no_prescription', 'service_outcome' => 'not_enough', 'service_outcome_note' => 'No sound'], false],
        [['close_kind' => 'unable_to_complete', 'closed_for_doctor' => true], false],
    ]);
});

it('knows its doctor factory: approved, papers in the future', function (): void {
    expect(Doctor::factory()->create()->status)->toBe('approved');
});

it('does not go back while there is a prescription, not even a draft: its words would be lost', function (): void {
    draftOf(['paracetamol']);

    schemaRefuses(fn () => (require database_path('migrations/2026_12_29_017010_prescription_signing.php'))->down(), 'prescriptions:drop-drafts');
    expect(Prescription::query()->count())->toBe(1);
});
