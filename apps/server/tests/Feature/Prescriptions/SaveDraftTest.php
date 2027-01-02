<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\Medicine;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Models\PrescriptionWarning;
use App\Modules\Prescriptions\Support\DraftInput;
use App\Modules\Prescriptions\Support\RxText;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RxFixtures;

/*
 * Writing (plan-WP-17 decisions 1 to 7): the first word makes the prescription with its number, the page sends the whole draft with the
 * version it knows, and nothing the page says about a medicine of the list is believed.
 */

beforeEach(function (): void {
    $this->clock = RxFixtures::bootWithRoles();
    RxFixtures::rules(['paracetamol', 'amoxicillin']);
    IngredientFactory::named('paracetamol, amoxicillin');
    [$this->consult, $this->doctor] = RxFixtures::writing();
});

it('says in words which field of a line is wrong, never its name in the code', function (string $locale, string $field, mixed $value, string $name): void {
    $this->withCredentials()->withUnencryptedCookie('locale', $locale);
    $words = RxFixtures::save($this->consult, [RxFixtures::lineInput(over: [$field => $value])])->assertStatus(422)->json('errors')["lines.0.{$field}"][0];

    expect($words)->toContain(RxText::in($locale, $name))->not->toContain('lines');
})->with(['en', 'bn'])->with([
    ['days', 400, 'rx_page.line.how_long'],
    ['everyHours', 99, 'rx_page.line.hours'],
    ['foodMinutes', 999, 'rx_page.line.minutes'],
]);

it('has the same limits in the form as at the server', function (): void {
    preg_match_all('/^    (\\w+): \\[(\\d+), (\\d+)\\],$/m', (string) file_get_contents(resource_path('js/kit/rx/new-line.ts')), $found, PREG_SET_ORDER);
    $form = array_column(array_map(static fn (array $one): array => [$one[1], "between:{$one[2]},{$one[3]}"], $found), 1, 0);
    $server = [];
    foreach (DraftInput::lineRules() as $field => $rules) {
        foreach ((array) $rules as $rule) {
            if (is_string($rule) && str_starts_with($rule, 'between:') && ! str_ends_with($field, '.*')) {
                $server[substr($field, strlen('lines.*.'))] = $rule;
            }
        }
    }
    ksort($form);
    ksort($server);

    expect($server)->not->toBeEmpty()->and($form)->toBe($server);
});

it('makes one prescription with its number at the first save and keeps it at the next', function (): void {
    $first = RxFixtures::save($this->consult, [RxFixtures::lineInput()])->assertOk();
    expect($first->json('number'))->toMatch('/\ARX-20\d\d-\d{6,}\z/')
        ->and($first->json('versionNo'))->toBe(1)
        ->and($first->json('lines.0.sentence.en'))->toStartWith('1+0+1. ');

    $second = RxFixtures::save($this->consult, [[...$first->json('lines.0'), 'days' => 7]], $first->json('version'), ['diagnosis' => 'Fever and cough'])->assertOk();
    expect($second->json('number'))->toBe($first->json('number'))
        ->and($second->json('lines.0.key'))->toBe($first->json('lines.0.key'))
        ->and(Prescription::query()->count())->toBe(1)
        ->and(PrescriptionItem::query()->sole()->duration_days)->toBe(7)
        ->and(PrescriptionVersion::query()->sole()->diagnosis_enc)->toBe('Fever and cough')
        ->and(DB::table('prescription_versions')->value('diagnosis_enc'))->not->toContain('cough');
});

it('refuses the save of a window that knows an old version, or none', function (): void {
    $first = RxFixtures::save($this->consult, [])->assertOk();
    RxFixtures::save($this->consult, [], $first->json('version'), ['diagnosis' => 'One'])->assertOk();

    RxFixtures::save($this->consult, [], $first->json('version'), ['diagnosis' => 'Two'])->assertStatus(409);
    RxFixtures::save($this->consult, [], null, ['diagnosis' => 'Three'])->assertStatus(409);
    expect(PrescriptionVersion::query()->sole()->diagnosis_enc)->toBe('One');
});

it('takes the name and the contents of a listed medicine from the list and not from the page', function (): void {
    $medicine = Medicine::factory()->create(['generic_name' => 'amoxicillin', 'brand_name' => 'Moxa', 'strength' => '500 mg']);
    $line = RxFixtures::lineInput(over: ['medicineId' => $medicine->id, 'name' => 'NAPA', 'strength' => '1 kg', 'contentIds' => [Ingredient::query()->where('name', 'paracetamol')->value('id')]]);

    $saved = RxFixtures::save($this->consult, [$line])->assertOk();
    expect($saved->json('lines.0.name'))->toBe('MOXA')
        ->and($saved->json('lines.0.strength'))->toBe('500 mg')
        ->and(array_column($saved->json('lines.0.contents'), 'name'))->toBe(['amoxicillin']);
});

it('takes a typed brand only with known contents and in English letters', function (): void {
    $content = Ingredient::query()->where('name', 'paracetamol')->value('id');
    $typed = fn (array $over): array => RxFixtures::lineInput(over: ['medicineId' => null, 'name' => 'Napa  Kid', 'contentIds' => [$content], ...$over]);

    RxFixtures::save($this->consult, [$typed(['contentIds' => []])])->assertStatus(422)->assertJsonValidationErrors('lines.0.contentIds');
    RxFixtures::save($this->consult, [$typed(['contentIds' => [(string) Str::uuid()]])])->assertStatus(422)->assertJsonValidationErrors('lines.0.contentIds');
    RxFixtures::save($this->consult, [$typed(['name' => 'নাপা'])])->assertStatus(422)->assertJsonValidationErrors('lines.0.name');
    expect(Prescription::query()->count())->toBe(0);

    expect(RxFixtures::save($this->consult, [$typed([])])->assertOk()->json('lines.0.name'))->toBe('NAPA KID');
});

it('works the number of times out itself and drops the fields of another kind', function (array $dose, array $stored): void {
    RxFixtures::save($this->consult, [RxFixtures::lineInput(over: [...['noon' => '0', 'night' => '0', 'maxPerDay' => '9', 'monthDay' => 9], ...$dose])])->assertOk();

    expect(PrescriptionItem::query()->sole()->only(array_keys($stored)))->toBe($stored);
})->with([
    'every second day' => [['kind' => 'every_days', 'stepDays' => 2, 'days' => 29], ['times_total' => 15, 'step_days' => 2, 'max_per_day' => null, 'month_day' => null]],
    'two days a week' => [['kind' => 'weekly', 'weekDays' => [4, 1, 4], 'days' => 28], ['times_total' => 8, 'week_days' => [1, 4], 'month_day' => null]],
    'monthly' => [['kind' => 'monthly', 'days' => 90], ['times_total' => 3, 'month_day' => 9]],
    'every eight hours' => [['kind' => 'every_hours', 'amount' => '1', 'everyHours' => 8], ['times_total' => null, 'every_hours' => 8, 'dose_morning' => null]],
    'once' => [['kind' => 'once', 'amount' => '1', 'days' => 9], ['duration_days' => null, 'times_total' => null, 'dose_morning' => null]],
]);

it('says on the field what is wrong with a dose', function (array $dose, string $field): void {
    RxFixtures::save($this->consult, [RxFixtures::lineInput(over: $dose)])->assertStatus(422)->assertJsonValidationErrors("lines.0.{$field}");
    expect(Prescription::query()->count())->toBe(0);
})->with([
    'nothing to take' => [['morning' => '0', 'night' => '0'], 'morning'],
    'a third of a tablet' => [['morning' => '0.3'], 'morning'],
    'half a capsule' => [['unit' => 'capsule', 'morning' => '0.5'], 'morning'],
    'no end' => [['days' => null], 'days'],
    'ten days a week' => [['kind' => 'weekly', 'weekDays' => [1], 'days' => 10], 'days'],
    'a week without days' => [['kind' => 'weekly', 'weekDays' => [], 'days' => 7], 'weekDays'],
    'as needed without a top' => [['kind' => 'as_needed', 'amount' => '1'], 'maxPerDay'],
    'a top below one dose' => [['kind' => 'as_needed', 'amount' => '2', 'maxPerDay' => '1'], 'maxPerDay'],
    'own words without the tick' => [['ownWords' => 'সকালে খালি পেটে'], 'ownWordsAgree'],
    'then, after nothing' => [['continuesKey' => 'gone'], 'continuesKey'],
]);

it('keeps the ends of a course together with "then"', function (): void {
    $medicine = Medicine::factory()->create(['generic_name' => 'paracetamol'])->id;
    $saved = RxFixtures::save($this->consult, [
        RxFixtures::lineInput(over: ['key' => 'a', 'medicineId' => $medicine, 'morning' => '2']),
        RxFixtures::lineInput(over: ['key' => 'b', 'medicineId' => $medicine, 'continuesKey' => 'a']),
    ])->assertOk();

    expect($saved->json('lines.1.continuesKey'))->toBe($saved->json('lines.0.key'))
        ->and($saved->json('lines.1.sentence.en'))->toStartWith('Then: ')
        ->and(array_column($saved->json('check.findings'), 'kind'))->not->toContain('duplicate');
});

it('keeps the answers to the warnings, and never a row for what waits or stops', function (): void {
    PersonAllergy::factory()->create(['person_id' => $this->consult->person_id, 'substance' => 'amoxicillin', 'substance_generic' => null]);
    $saved = RxFixtures::save($this->consult, [RxFixtures::lineInput('amoxicillin')])->assertOk();
    $finding = collect($saved->json('check.findings'))->firstWhere('kind', 'allergy');
    expect($finding)->toMatchArray(['level' => 'serious', 'answered' => false])
        ->and(PrescriptionWarning::query()->count())->toBe(0);

    $answer = fn (string $text): array => ['answers' => [['key' => $finding['key'], 'text' => $text]]];
    $short = RxFixtures::save($this->consult, $saved->json('lines'), $saved->json('version'), $answer('ok'))->assertOk();
    expect(collect($short->json('check.findings'))->firstWhere('kind', 'allergy')['answered'])->toBeFalse();

    $long = RxFixtures::save($this->consult, $saved->json('lines'), $short->json('version'), $answer('Took it last month without harm'))->assertOk();
    expect(collect($long->json('check.findings'))->firstWhere('kind', 'allergy')['answered'])->toBeTrue()
        ->and(PrescriptionWarning::query()->sole()->override_reason_enc)->toBe('Took it last month without harm');
});

it('takes no word after the signature, after 14 days, or when the patient gets money back', function (array $values, string $code): void {
    $this->consult->update(['status' => 'closed', 'closed_at' => $this->clock->now(), 'closed_by' => $this->doctor->id, 'close_reason_enc' => 'x', ...$values]);

    RxFixtures::save($this->consult, [])->assertStatus(409)->assertJsonPath('code', $code);
    expect(Prescription::query()->count())->toBe(0);
})->with([
    'closed for a doctor' => [['close_kind' => 'unable_to_complete', 'closed_for_doctor' => true], 'closed_without_care'],
    'money goes back' => [['close_kind' => 'no_prescription', 'service_outcome' => 'not_enough', 'service_outcome_note' => 'No sound'], 'money_goes_back'],
]);

it('lets the doctor write after "no prescription" by mistake', function (): void {
    $this->consult->update(['status' => 'closed', 'closed_at' => $this->clock->now(), 'closed_by' => $this->doctor->id, 'close_reason_enc' => 'x', 'close_kind' => 'no_prescription']);

    RxFixtures::save($this->consult, [])->assertOk();
});

it('is not there for another doctor, before the call, or after the days of reading', function (): void {
    [$other, $doctor] = RxFixtures::writing();
    RxFixtures::save($this->consult, [])->assertNotFound();
    $this->getJson("/console/consults/{$this->consult->id}/prescription")->assertNotFound();
    RxFixtures::save($other, [])->assertOk();

    $this->clock->advance('15 days');
    RxFixtures::freshLogin($doctor);
    RxFixtures::save($other, [])->assertNotFound();
});

it('puts what the patient says into the profile with the doctor as its source, once', function (): void {
    foreach ([1, 2] as $time) {
        $this->postJson("/console/consults/{$this->consult->id}/prescription/allergies", ['words' => 'Red tablets'])->assertCreated()
            ->assertExactJson(['words' => 'Red tablets', 'saidBy' => 'doctor']);
    }

    expect(PersonAllergy::query()->where('person_id', $this->consult->person_id)->sole()->only(['substance', 'source', 'recorded_by']))
        ->toBe(['substance' => 'Red tablets', 'source' => 'doctor', 'recorded_by' => $this->doctor->id]);
});

it('shows the page with the patient, the draft and what is missing', function (): void {
    RxFixtures::save($this->consult, [RxFixtures::lineInput()])->assertOk();

    $page = $this->getJson("/console/consults/{$this->consult->id}/prescription")->assertOk();
    expect($page->json('draft.lines'))->toHaveCount(1)
        ->and($page->json('refusal'))->toBeNull()
        ->and($page->json('signed'))->toBeNull()
        ->and($page->json('missingForSigning'))->toBe([])
        ->and($page->json('patient.name'))->toBeString()
        ->and(DB::table('access_logs')->where('person_id', $this->consult->person_id)->count())->toBe(1);
});
