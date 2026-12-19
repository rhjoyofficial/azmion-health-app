<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Modules\Services\Models\Partner;
use App\Modules\Support\RuleData\HospitalEntries;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\RuleDataFixtures;

/*
 * The hospitals entry handler (plan-WP-09 decisions 18 and 19, spec/08 3.6), registered by the Support provider: the
 * code of an upazila (read through Core's AreaTree), both names, the kind, a phone and an address, emergency yes or
 * no, and a map point with both coordinates or neither. The list has an order. The partner link is not edited here.
 */

beforeEach(function (): void {
    RuleDataFixtures::boot();
    RuleDataFixtures::signIn(RuleDataFixtures::staff(['ML']), stepUp: true);
    $this->rules = app(RuleSetService::class);
    $this->draft = $this->rules->createDraft(RuleSetKind::Hospitals, 'Hospitals', 'Test list');
    $this->entry = fn (array $values = []): array => RuleDataFixtures::validEntry(RuleSetKind::Hospitals, $values);
    $this->errors = function (Closure $write): array {
        try {
            $write();
        } catch (ValidationException $refused) {
            return array_keys($refused->errors());
        }

        throw new RuntimeException('the write passed');
    };
});

it('is the handler of its kind, with the columns of the table and the CSV', function (): void {
    $handler = $this->rules->entries(RuleSetKind::Hospitals);

    expect($handler)->toBeInstanceOf(HospitalEntries::class)
        ->and($handler->columns())->toBe(['upazila_code', 'name_en', 'name_bn', 'kind', 'phone', 'address', 'has_emergency', 'lat', 'lng'])
        ->and($handler->columnTypes()['has_emergency'])->toBe(['type' => 'bool', 'allowed' => null])
        ->and($handler->columnTypes()['upazila_code'])->toBe(['type' => 'area', 'allowed' => null])
        ->and($handler->ordered())->toBeTrue();
});

it('adds a hospital in an upazila, reads yes and no for emergency, and gives the cells back', function (string $cell, bool $stored): void {
    $id = $this->rules->writeEntry($this->draft, null, ($this->entry)(['has_emergency' => $cell]));

    $row = collect($this->rules->entries(RuleSetKind::Hospitals)->rows($this->draft))->firstWhere('id', $id);
    expect(DB::table('hospitals')->where('id', $id)->value('upazila_id'))->toBe(DB::table('areas')->where('code', '100409')->value('id'))
        ->and($row['upazila_code'])->toBe('100409')
        ->and($row['has_emergency'])->toBe($stored)
        ->and($row['lat'])->toBe('22.139000')
        ->and($row['lng'])->toBe('90.229000');
})->with([
    ['yes', true], ['no', false], ['true', true], ['false', false], ['1', true], ['0', false], ['YES', true],
]);

it('takes a hospital with no map point, no phone and no address', function (): void {
    $id = $this->rules->writeEntry($this->draft, null, ($this->entry)(['lat' => null, 'lng' => '', 'phone' => null, 'address' => '']));

    expect(DB::table('hospitals')->where('id', $id)->first(['lat', 'lng', 'phone', 'address']))->toEqual((object) ['lat' => null, 'lng' => null, 'phone' => null, 'address' => null]);
});

it('refuses a hospital that breaks the hospital rules, naming the field', function (array $values, string $field): void {
    expect(($this->errors)(fn () => $this->rules->writeEntry($this->draft, null, ($this->entry)($values))))->toContain($field)
        ->and(DB::table('hospitals')->where('rule_set_id', $this->draft->id)->count())->toBe(0);
})->with([
    'a district code' => [['upazila_code' => '1004'], 'upazila_code'],
    'an unknown code' => [['upazila_code' => '999999'], 'upazila_code'],
    'no upazila' => [['upazila_code' => null], 'upazila_code'],
    'a kind outside the list' => [['kind' => 'pharmacy'], 'kind'],
    'emergency that is not yes or no' => [['has_emergency' => 'maybe'], 'has_emergency'],
    'a latitude without a longitude' => [['lng' => null], 'lng'],
    'a longitude without a latitude' => [['lat' => null], 'lat'],
    'a latitude beyond 90' => [['lat' => '91'], 'lat'],
    'a longitude that is a word' => [['lng' => 'east'], 'lng'],
    'no English name' => [['name_en' => ''], 'name_en'],
    'no Bangla name' => [['name_bn' => null], 'name_bn'],
]);

it('refuses the same hospital name twice in one upazila, and reorders the list', function (): void {
    $a = $this->rules->writeEntry($this->draft, null, ($this->entry)());
    $b = $this->rules->writeEntry($this->draft, null, ($this->entry)(['upazila_code' => '100428', 'name_en' => 'Barguna District Hospital', 'kind' => 'district_hospital']));

    expect(($this->errors)(fn () => $this->rules->writeEntry($this->draft, null, ($this->entry)(['name_en' => 'AMTALI Upazila Health Complex']))))->toContain('name_en');

    $this->rules->reorderEntries($this->draft, [$b, $a]);
    expect(DB::table('hospitals')->where('rule_set_id', $this->draft->id)->orderBy('sort')->pluck('id')->all())->toBe([$b, $a]);
});

it('keeps the partner link of a hospital when the row is changed', function (): void {
    $id = $this->rules->writeEntry($this->draft, null, ($this->entry)());
    $partner = (string) Partner::factory()->create()->getKey();
    DB::table('hospitals')->where('id', $id)->update(['partner_id' => $partner]);

    $this->rules->writeEntry($this->draft, $id, ($this->entry)(['phone' => '01300000999']));

    expect(DB::table('hospitals')->where('id', $id)->value('partner_id'))->toBe($partner)
        ->and(DB::table('hospitals')->where('id', $id)->value('phone'))->toBe('01300000999');
});

it('keys a hospital by its upazila and its English name for the diff', function (): void {
    expect($this->rules->entries(RuleSetKind::Hospitals)->naturalKey(['upazila_code' => '100409', 'name_en' => 'Amtali Upazila Health Complex']))
        ->toBe('100409|amtali upazila health complex');
});
