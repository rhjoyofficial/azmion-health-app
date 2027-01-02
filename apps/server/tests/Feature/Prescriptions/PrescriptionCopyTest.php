<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\ExportBundle;
use App\Modules\Accounts\Support\Export\ExportFile;
use App\Modules\Accounts\Support\Export\FhirShape;
use App\Modules\Prescriptions\DataRights\PrescriptionsSection;
use App\Modules\Prescriptions\Documents\LineText;
use App\Modules\Prescriptions\Models\MedicationReminder;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\CourseDays;
use App\Modules\Prescriptions\Support\PrescriptionWords;
use App\Modules\Prescriptions\Support\RxText;
use Carbon\CarbonImmutable;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\PeopleFixtures;
use Tests\Support\RxFixtures;

/*
 * The prescriptions of a person in the copy of their data, and at a deletion (plan-WP-17 decisions 20 and 40).
 */

const COPY_NOTES = ['label' => 'prescription_notes', 'parts' => [['word' => 'prescription_notes']]];

beforeEach(function (): void {
    RxFixtures::bootWithRoles();
    Queue::fake();
    RxFixtures::rules(['paracetamol', 'loratadine']);
    array_map(IngredientFactory::named(...), ['paracetamol', 'loratadine']);
    [$this->user, $this->person] = PeopleFixtures::patient();
    DB::table('persons')->where('id', $this->person->id)->update(['preferred_language' => 'en']);
    $this->sign = function (): Prescription {
        [$this->consult, $this->doctor] = RxFixtures::writing(person: $this->person);

        return RxFixtures::signed($this->consult);
    };
    $this->copy = function (): array {
        app(PrescriptionsSection::class)->export($this->person->id, $bundle = new ExportBundle);

        return $bundle->sections()[PrescriptionsSection::KEY];
    };
});

it('holds the words of the patient and the medicines in the form of FHIR, and nothing of the doctor\'s own part', function (): void {
    $paper = ($this->sign)();
    $copy = ($this->copy)();
    $line = collect($copy['lines'])->firstWhere('label', 'prescription_medicine')['parts'];
    $text = (string) json_encode($copy, JSON_UNESCAPED_UNICODE);

    expect($copy['lines'][0]['label'])->toBe('prescription')->and($copy['lines'][0]['parts'][0])->toBe($paper->number)
        ->and($line[1])->toContain('paracetamol')
        ->and(array_column($copy['resources'], 'resourceType'))->toBe(['MedicationRequest'])
        ->and($copy['resources'][0])->toMatchArray(['status' => 'active', 'intent' => 'order', 'subject' => ['reference' => "Patient/{$this->person->id}"]]);
    $patient = ['resourceType' => 'Patient', 'id' => $this->person->id, 'name' => [['text' => 'Rahima']], 'gender' => 'female', 'birthDate' => '1990-01-01'];
    $of = static fn (array $check): array => array_values(array_filter($check['errors'], static fn (string $error): bool => str_starts_with($error, 'MedicationRequest')));
    $bundle = static fn (array $resources): array => ['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => array_map(static fn (array $one): array => ['resource' => $one], [$patient, ...$resources])];
    expect($of(FhirShape::check($bundle($copy['resources']))))->toBe([])
        ->and($of(FhirShape::check($bundle([['status' => 'signed'] + $copy['resources'][0]]))))->toHaveCount(1);

    $facts = PrescriptionVersion::query()->whereKey($paper->current_version_id)->sole()->record_words_enc;
    foreach (['pregnan', 'warning', 'facts', 'askedBy'] as $word) {
        expect(stripos($text, $word))->toBeFalse("{$word} stands in the copy");
    }
    expect($facts)->not->toBeNull();
});

it('tells of each medicine everything its page and its paper tell, and the own words of the doctor never instead of the dose', function (string $locale): void {
    DB::table('persons')->where('id', $this->person->id)->update(['preferred_language' => $locale]);
    [$consult] = RxFixtures::writing(person: $this->person);
    $paper = RxFixtures::signed($consult, line: ['foodMinutes' => 30, 'ownWords' => 'With a glass of water', 'ownWordsAgree' => true], over: [
        'adviceBn' => 'বেশি পানি খাবেন', 'adviceEn' => 'Drink more water', 'followUpAfterDays' => 7, 'tests' => [['name' => 'CBC', 'note' => 'In the morning']],
    ]);
    $signed = app(PrescriptionWords::class)->readPatient((string) PrescriptionVersion::query()->whereKey($paper->current_version_id)->sole()->patient_words_enc);
    $medicine = $signed->lines[0];
    $sentence = $locale === 'en' ? $medicine->sentenceEn : $medicine->sentenceBn;
    expect($sentence)->toContain('1+0+1')->toContain('30');

    app(PrescriptionsSection::class)->export($this->person->id, $bundle = new ExportBundle);
    $texts = ExportFile::build($this->person->refresh(), $bundle, CarbonImmutable::now())['texts'];
    $dosage = json_decode($texts['data.json'], true, flags: JSON_THROW_ON_ERROR)['entry'][0]['resource']['dosageInstruction'][0];

    // The sentence first, and the own words after it.
    expect($dosage['text'])->toBe("{$sentence}\nWith a glass of water")
        ->and($dosage['route']['text'])->toBe(RxText::in($locale, 'rx_paper.route.oral'))
        ->and(strpos($texts['summary.html'], e($sentence)))->toBeInt()->toBeLessThan((int) strpos($texts['summary.html'], 'With a glass of water'));
    foreach ([trim("{$medicine->name} {$medicine->strength}"), RxText::in($locale, 'rx_paper.route.oral'), app(LineText::class)->toSell($medicine, $locale), app(CourseDays::class)->of($signed)[0]->last,
        'বেশি পানি খাবেন', 'Drink more water', $signed->followUpOn, 'CBC', 'In the morning', $signed->doctorDegrees, $signed->diagnosis] as $said) {
        expect($texts['summary.html'])->toContain(e((string) $said));
    }
    foreach (MedicationReminder::query()->where('person_id', $this->person->id)->sole()->times_local as $time) {
        expect($texts['summary.html'])->toContain(substr($time, 0, 5));
    }
})->with(['en', 'bn']);

it('gives the sentence alone where the doctor wrote no own words', function (): void {
    ($this->sign)();
    $copy = ($this->copy)();

    expect($copy['resources'][0]['dosageInstruction'][0]['text'])->toStartWith('1+0+1')->not->toContain("\n");
});

it('says that doctors keep notes, in every copy and in the same words, with a prescription and without one', function (): void {
    $empty = ($this->copy)();
    ($this->sign)();
    $full = ($this->copy)();

    expect($empty)->toBe(['resources' => [], 'lines' => [COPY_NOTES], 'files' => []])->and(end($full['lines']))->toBe(COPY_NOTES);
});

it('says why a prescription was changed, at the version that the reason belongs to', function (): void {
    $paper = ($this->sign)();
    RxFixtures::post("/console/prescriptions/{$paper->id}/change", ['reason' => 'The dose was too high'])->assertCreated();
    RxFixtures::signedChange($this->consult, 'loratadine');

    $lines = ($this->copy)()['lines'];
    $reasons = array_values(array_filter($lines, fn (array $line): bool => $line['label'] === 'prescription_changed'));
    expect($reasons)->toBe([['label' => 'prescription_changed', 'parts' => ['The dose was too high']]]);
    // Under the head of version 2, whichever of the two the copy tells first.
    $head = null;
    foreach ($lines as $line) {
        $head = $line['label'] === 'prescription' ? $line['parts'] : $head;
        if ($line['label'] === 'prescription_changed') {
            expect($head)->toContain(['word' => 'prescription_status.signed']);
        }
    }
});

it('holds a version that was cancelled, and shows no words that nobody signed', function (): void {
    $paper = ($this->sign)();
    RxFixtures::post("/console/prescriptions/{$paper->id}/cancel", ['reason' => 'She must not take it any more'])->assertOk();
    $lines = ($this->copy)()['lines'];
    expect($lines[0]['parts'])->toContain(['word' => 'prescription_status.cancelled'])
        ->and(collect($lines)->firstWhere('label', 'prescription_cancelled')['parts'])->toBe(['She must not take it any more']);

    // Touched behind our back: with the guards of the table switched off, as only somebody inside the database can.
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::table('prescription_versions')->where('id', $paper->current_version_id)->update(['content_hash' => DB::raw("decode(repeat('ab', 32), 'hex')")]);
    DB::statement('SET LOCAL session_replication_role = origin');
    $touched = ($this->copy)();
    expect($touched['resources'])->toBe([])->and(array_column($touched['lines'], 'label'))->toBe(['prescription', 'prescription', 'prescription_notes']);
});

it('lets the bells go at a deletion and keeps what was signed', function (): void {
    $paper = ($this->sign)();
    [$other, $record] = PeopleFixtures::patient('Kamal Hossain');
    [$consult] = RxFixtures::writing(person: $record);
    RxFixtures::signed($consult);
    expect(MedicationReminder::query()->where('person_id', $this->person->id)->count())->toBeGreaterThan(0);

    $report = DB::transaction(fn () => app(PrescriptionsSection::class)->erase($this->person->id, new ErasureContext(new ErasureRun('data_rights', 'data_rights.deletion_request', 'at once', (string) Str::uuid7(), $this->person->id), $this->person->id, $this->user->id)));

    expect(MedicationReminder::query()->where('person_id', $this->person->id)->count())->toBe(0)
        ->and(MedicationReminder::query()->where('person_id', $record->id)->count())->toBeGreaterThan(0)
        ->and(Prescription::query()->whereKey($paper->id)->exists())->toBeTrue()
        ->and((string) json_encode($report->lines()))->toContain('part of the health record');
});
