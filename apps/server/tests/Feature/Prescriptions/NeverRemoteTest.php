<?php

declare(strict_types=1);

use App\Modules\Prescriptions\Checks\Level;
use App\Modules\Prescriptions\Models\Ingredient;
use Database\Factories\Prescriptions\PrescriptionVersionFactory;
use Illuminate\Support\Facades\DB;
use Tests\Support\RxFixtures;

/*
 * Never by telemedicine (plan-WP-17 decision 10) as the checker says it, before the trigger would refuse the signature: over every rule,
 * inside a mixture, by a typed brand; and the free text that only asks for a tick (decision 4).
 */

beforeEach(function (): void {
    RxFixtures::boot();
    $this->consult = RxFixtures::ended();
    $this->version = RxFixtures::draft($this->consult);
});

it('stops a forbidden content over a rule that allows it, alone and in a mixture', function (string $contents): void {
    RxFixtures::rules(['aspirin', 'paracetamol', 'codeine']);
    $item = RxFixtures::typed($this->version, 'MIXA', $contents);

    $stops = RxFixtures::check($this->version)->stops();

    expect($stops)->toHaveCount(1)
        ->and($stops[0]->itemId)->toBe($item->id)
        ->and($stops[0]->textEn)->toBe('codeine: never by telemedicine. Take this line out.')
        ->and($stops[0]->sayDoNotStop)->toBeTrue();
})->with(['alone' => 'codeine', 'first of a mixture' => 'paracetamol + codeine', 'last of a mixture' => 'aspirin + codeine']);

it('stops a line whose contents nobody knows', function (): void {
    RxFixtures::rules(['paracetamol']);
    $item = RxFixtures::typed($this->version, 'SOMETHING', 'paracetamol');
    DB::table('prescription_item_ingredients')->where('item_id', $item->id)->delete();

    expect(RxFixtures::told(RxFixtures::check($this->version)->stops()))->toBe(['stop not_checked SOMETHING: no known content. Choose the contents from the list.']);
});

it('stops a typed brand that names something the line does not hold', function (string $brand, string $word): void {
    RxFixtures::rules(['paracetamol']);
    RxFixtures::typed($this->version, $brand, 'paracetamol');

    expect(RxFixtures::told(RxFixtures::check($this->version)->stops()))->toBe(['stop words '.mb_strtoupper($brand)." names something else: {$word}. Take the medicine from the list, or write another name."]);
})->with([['DIAZEPAM', 'diazepam'], ['DIAZEPAM5', 'diazepam'], ['Forte DIAZEPAM 5MG', 'diazepam']]);

it('stops a typed brand that is on the list, or was on it with another content', function (): void {
    RxFixtures::rules(['paracetamol', 'ibuprofen']);
    $old = RxFixtures::line(RxFixtures::draft(RxFixtures::ended()), 'ibuprofen');
    $brand = mb_strtoupper((string) DB::table('medicines')->where('id', $old->medicine_id)->value('brand_name'));
    RxFixtures::typed($this->version, $brand, 'ibuprofen');
    expect(RxFixtures::told(RxFixtures::check($this->version)->stops()))->toBe(["stop words {$brand} is on the medicine list. Take it from there."]);

    DB::table('medicines')->where('id', $old->medicine_id)->update(['is_active' => false]);
    expect(RxFixtures::check($this->version)->stops())->toBe([]);

    $other = RxFixtures::draft(RxFixtures::ended());
    RxFixtures::typed($other, $brand.' FORTE', 'paracetamol');
    expect(RxFixtures::check($other)->stops())->toHaveCount(1);
});

it('lets an honest name pass: the hit lies inside the name of a chosen content', function (): void {
    Ingredient::factory()->create(['name' => 'insulin']);
    RxFixtures::rules(['insulin glargine']);
    RxFixtures::typed($this->version, 'INSULIN GLARGINE PEN', 'insulin glargine');

    expect(RxFixtures::check($this->version)->stops())->toBe([]);
});

it('asks for a tick when the advice, a test or own words name something forbidden, and does not stop', function (string $where): void {
    RxFixtures::rules(['paracetamol']);
    $item = RxFixtures::line($this->version, 'paracetamol', $where === 'own words' ? ['instructions_bn' => 'Stop taking diazepam.', 'own_words_agree' => true] : []);
    if ($where === 'advice') {
        $this->version->update(['advice_en' => 'Stop taking Diazepam, slowly.']);
    } elseif ($where === 'test') {
        DB::table('prescription_tests')->insert(['version_id' => $this->version->id, 'test_name' => 'diazepam level', 'sort' => 1]);
    }

    $result = RxFixtures::check($this->version);

    expect($result->stops())->toBe([])
        ->and($result->toAnswer())->toHaveCount(1)
        ->and($result->toAnswer()[0]->level)->toBe(Level::Tick)
        ->and($result->toAnswer()[0]->asks)->toBe('not_prescribed')
        ->and($result->toAnswer()[0]->itemId)->toBe($where === 'own words' ? $item->id : null);
})->with(['advice', 'test', 'own words']);

it('stops what the database would refuse at the signature, for each name of the law', function (): void {
    RxFixtures::rules(['paracetamol']);
    $names = Ingredient::query()->where('never_remote', true)->where('name', 'not like', '%(%')->orderBy('name')->limit(12)->pluck('name');
    foreach ($names as $name) {
        $version = RxFixtures::draft(RxFixtures::ended());
        RxFixtures::typed($version, 'BRAND', $name);
        expect(RxFixtures::check($version)->stops())->toHaveCount(1);
        schemaRefuses(fn () => PrescriptionVersionFactory::sign($version), 'is never written by telemedicine');
    }
});
