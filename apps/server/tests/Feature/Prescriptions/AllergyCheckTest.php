<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Prescriptions\Checks\Level;
use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\IngredientGroup;
use App\Modules\Prescriptions\Support\SafetyFacts;
use Illuminate\Support\Facades\DB;
use Tests\Support\RxFixtures;

/*
 * Allergies (plan-WP-17 decision 16): the profile and the answer of today are compared with each content, by name, other name and group.
 * What cannot be compared is named.
 */

beforeEach(function (): void {
    RxFixtures::boot();
    RxFixtures::rules(['amoxicillin', 'clavulanic acid']);
    $this->version = RxFixtures::draft(RxFixtures::ended());
    $this->item = RxFixtures::line($this->version, 'amoxicillin + clavulanic acid');
    $this->amoxicillin = Ingredient::query()->where('name', 'amoxicillin')->sole();
    $this->profile = fn (string $substance): PersonAllergy => PersonAllergy::factory()->create([
        'person_id' => DB::table('prescriptions')->where('id', $this->version->prescription_id)->value('person_id'), 'substance' => $substance, 'substance_generic' => null,
    ]);
    $this->today = fn (string ...$words) => $this->version->update(['safety_facts_enc' => (new SafetyFacts('these', array_values($words)))->toJson()]);
    $this->serious = fn (): array => array_values(array_filter(RxFixtures::check($this->version)->findings, static fn ($one): bool => $one->level === Level::Serious));
});

it('finds an allergy by the name of a content, from the profile and told today', function (string $from): void {
    ($this->{$from})('Amoxicillin, red skin');

    $found = ($this->serious)();

    expect($found)->toHaveCount(1)
        ->and($found[0]->itemId)->toBe($this->item->id)
        ->and($found[0]->textEn)->toBe('amoxicillin: the patient has an allergy written down: Amoxicillin, red skin.');
})->with(['profile', 'today']);

it('finds it by another name and by a living group, and not by an ended one', function (): void {
    DB::table('ingredient_names')->insert(['name' => 'amoxycillin', 'ingredient_id' => $this->amoxicillin->id, 'is_sample' => true]);
    ($this->today)('AMOXYCILLIN');
    expect(($this->serious)())->toHaveCount(1);

    ($this->today)('Penicillins');
    expect(($this->serious)())->toBe([]);

    IngredientGroup::factory()->create(['group_name' => 'penicillins', 'ingredient_id' => $this->amoxicillin->id, 'is_sample' => true]);
    expect(($this->serious)())->toHaveCount(1);
});

it('names what it cannot compare, from both, and never says that all is well', function (): void {
    ($this->profile)('লাল ট্যাবলেট');
    ($this->today)('red tablets');

    $quiet = array_values(array_filter(RxFixtures::check($this->version)->findings, static fn ($one): bool => $one->kind === 'not_checked'));

    expect(array_map(static fn ($one): string => $one->textEn, $quiet))->toBe([
        'The patient wrote: "লাল ট্যাবলেট". The app cannot check this.', 'The patient wrote: "red tablets". The app cannot check this.',
    ])->and($quiet[0]->level)->toBe(Level::Quiet)->and($quiet[0]->code)->toBe('allergy_words:1');
});

it('says one allergy once for a content, also when it stands in both places', function (): void {
    ($this->profile)('amoxicillin');
    ($this->today)('amoxicillin');

    expect(($this->serious)())->toHaveCount(1)->and(($this->serious)()[0]->code)->toBe("allergy:{$this->amoxicillin->id}");
});
