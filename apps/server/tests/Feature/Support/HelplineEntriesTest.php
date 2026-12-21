<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Modules\Support\RuleData\HelplineEntries;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\RuleDataFixtures;

/*
 * The helplines entry handler (plan-WP-09 decisions 18 and 19, spec/08 3.6), registered by the Support provider: both
 * names, a number of digits only (3 to 15), a scope, and an area that agrees with it: none for a national helpline,
 * the code of a district or of an upazila otherwise (the area is read through Core's AreaTree, never from the areas
 * table). The list has an order. Publishing without the national 999 row is refused (RuleSetPublishRulesTest).
 */

beforeEach(function (): void {
    RuleDataFixtures::boot();
    RuleDataFixtures::signIn(RuleDataFixtures::staff(['ML']), stepUp: true);
    $this->rules = app(RuleSetService::class);
    $this->draft = $this->rules->createDraft(RuleSetKind::Helplines, 'Helplines', 'Test list');
    $this->entry = fn (array $values = []): array => RuleDataFixtures::validEntry(RuleSetKind::Helplines, $values);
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
    $handler = $this->rules->entries(RuleSetKind::Helplines);

    expect($handler)->toBeInstanceOf(HelplineEntries::class)
        ->and($handler->columns())->toBe(['name_en', 'name_bn', 'number', 'scope', 'area_code', 'available'])
        ->and($handler->columnTypes()['area_code'])->toBe(['type' => 'area', 'allowed' => null])
        ->and($handler->ordered())->toBeTrue();
});

it('adds a national, a district and an upazila helpline, and gives the area back as its code', function (): void {
    $this->rules->writeEntry($this->draft, null, ($this->entry)());
    $district = $this->rules->writeEntry($this->draft, null, ($this->entry)(['name_en' => 'Barguna control room', 'number' => '0448000000', 'scope' => 'district', 'area_code' => '1004']));
    $upazila = $this->rules->writeEntry($this->draft, null, ($this->entry)(['name_en' => 'Amtali desk', 'number' => '01300000401', 'scope' => 'upazila', 'area_code' => '100409']));

    $rows = collect($this->rules->entries(RuleSetKind::Helplines)->rows($this->draft))->keyBy('id');
    expect(DB::table('helplines')->where('id', $district)->value('area_id'))->toBe(DB::table('areas')->where('code', '1004')->value('id'))
        ->and($rows[$district]['area_code'])->toBe('1004')
        ->and($rows[$upazila]['area_code'])->toBe('100409')
        ->and(array_column($rows->all(), 'area_code'))->toContain(null)
        ->and(DB::table('helplines')->where('rule_set_id', $this->draft->id)->orderBy('sort')->pluck('number')->all())->toBe(['999', '0448000000', '01300000401']);
});

it('refuses a helpline that breaks the helpline rules, naming the field', function (array $values, string $field): void {
    expect(($this->errors)(fn () => $this->rules->writeEntry($this->draft, null, ($this->entry)($values))))->toContain($field)
        ->and(DB::table('helplines')->where('rule_set_id', $this->draft->id)->count())->toBe(0);
})->with([
    'a number with letters' => [['number' => 'Sample 0448'], 'number'],
    'a number with a dash' => [['number' => '0448-000000'], 'number'],
    'a number of two digits' => [['number' => '99'], 'number'],
    'a number of sixteen digits' => [['number' => '0123456789012345'], 'number'],
    'a scope outside the list' => [['scope' => 'division'], 'scope'],
    'a national helpline with an area' => [['area_code' => '1004'], 'area_code'],
    'a district helpline without an area' => [['scope' => 'district', 'area_code' => null], 'area_code'],
    'a district helpline on an upazila' => [['scope' => 'district', 'area_code' => '100409'], 'area_code'],
    'an upazila helpline on a district' => [['scope' => 'upazila', 'area_code' => '1004'], 'area_code'],
    'an area code that does not exist' => [['scope' => 'upazila', 'area_code' => '999999'], 'area_code'],
    'no English name' => [['name_en' => ''], 'name_en'],
    'no Bangla name' => [['name_bn' => null], 'name_bn'],
]);

it('refuses the same number twice in one area, and takes it in another', function (): void {
    $this->rules->writeEntry($this->draft, null, ($this->entry)(['scope' => 'upazila', 'area_code' => '100409', 'number' => '01300000401']));

    expect(($this->errors)(fn () => $this->rules->writeEntry($this->draft, null, ($this->entry)(['name_en' => 'Again', 'scope' => 'upazila', 'area_code' => '100409', 'number' => '01300000401']))))->toContain('number')
        ->and($this->rules->writeEntry($this->draft, null, ($this->entry)(['scope' => 'upazila', 'area_code' => '100428', 'number' => '01300000401'])))->toBeString();
});

it('reorders the helplines as given', function (): void {
    $a = $this->rules->writeEntry($this->draft, null, ($this->entry)());
    $b = $this->rules->writeEntry($this->draft, null, ($this->entry)(['name_en' => 'Health helpline', 'number' => '16263']));

    $this->rules->reorderEntries($this->draft, [$b, $a]);

    expect(DB::table('helplines')->where('rule_set_id', $this->draft->id)->orderBy('sort')->pluck('id')->all())->toBe([$b, $a]);
});

it('keys a helpline by scope, area and number for the diff', function (): void {
    $handler = $this->rules->entries(RuleSetKind::Helplines);

    expect($handler->naturalKey(['scope' => 'national', 'area_code' => null, 'number' => '999', 'name_en' => 'x']))->toBe('national||999')
        ->and($handler->naturalKey(['scope' => 'upazila', 'area_code' => '100409', 'number' => '01300000401']))->toBe('upazila|100409|01300000401');
});
