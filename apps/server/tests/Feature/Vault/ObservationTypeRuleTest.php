<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\RuleDataFixtures;
use Tests\Support\RuleSetFixtures;

/*
 * The danger list and the list of values people may type fit together (plan-WP-18 decision 25 b). A rule and a value meet only on exactly
 * the same code and unit, so a list that names another unit, or forgets a value, would leave a dangerous number without an alert.
 */

beforeEach(function (): void {
    RuleDataFixtures::boot();
    RuleDataFixtures::signIn(RuleDataFixtures::staff(['ML']), stepUp: true);
    $this->rules = app(RuleSetService::class);
    $this->handler = $this->rules->entries(RuleSetKind::CriticalValues);
    $this->draft = $this->rules->createDraft(RuleSetKind::CriticalValues, 'Critical values', 'Test list');
    $this->refused = function (array $values): array {
        try {
            $this->rules->writeEntry($this->draft, null, RuleDataFixtures::validEntry(RuleSetKind::CriticalValues, $values));
        } catch (ValidationException $refused) {
            return array_keys($refused->errors());
        }

        return [];
    };
});

it('offers the codes and the units of the active types, so nobody types them', function (): void {
    DB::table('observation_types')->where('code', 'sodium')->update(['is_active' => false]);

    $types = $this->handler->columnTypes();
    expect($types['code']['type'])->toBe('enum')
        ->and($types['code']['allowed'])->toContain('glucose', 'weight')->not->toContain('sodium')
        ->and($types['unit']['allowed'])->toContain('mmol/L', 'g/dL')
        ->and($types['unit']['allowed'])->toBe(array_values(array_unique($types['unit']['allowed'])));
});

it('refuses a code or a unit that nobody can type', function (array $values, array $fields): void {
    expect(($this->refused)($values))->toBe($fields)
        ->and(DB::table('critical_value_rules')->count())->toBe(0);
})->with([
    'another word for the same value' => [['code' => 'sugar'], ['code']],
    'the unit of another country' => [['code' => 'glucose', 'unit' => 'mg/dL'], ['unit']],
]);

it('refuses a limit that no number in the form can pass, because its alert would never come', function (array $values, string $field): void {
    expect(($this->refused)(['code' => 'glucose', ...$values]))->toBe([$field]);
})->with([
    // 450 is a sugar in mg/dL; the box takes 0.5 to 60 mmol/L.
    'the high one' => [['low_critical' => '3', 'high_critical' => '450'], 'high_critical'],
    'the low one' => [['low_critical' => '0.2', 'high_critical' => '25'], 'low_critical'],
]);

it('is published only when every value that needs limits has them', function (): void {
    foreach (RuleDataFixtures::everyDangerEntry() as $entry) {
        $this->rules->writeEntry($this->draft, null, RuleDataFixtures::validEntry(RuleSetKind::CriticalValues, $entry));
    }
    expect($this->handler->validateForPublish($this->draft))->toBe([]);

    DB::table('critical_value_rules')->where('rule_set_id', $this->draft->id)->where('code', 'glucose')->delete();
    expect(implode(' ', $this->handler->validateForPublish($this->draft)))->toContain('glucose (mmol/L)')->not->toContain('weight')->not->toContain('potassium');
});

it('names a value whose unit was changed after the draft was written', function (): void {
    foreach (RuleDataFixtures::everyDangerEntry() as $entry) {
        $this->rules->writeEntry($this->draft, null, RuleDataFixtures::validEntry(RuleSetKind::CriticalValues, $entry));
    }
    $type = (array) DB::table('observation_types')->where('code', 'potassium')->first();
    DB::table('observation_types')->where('code', 'potassium')->update(['is_active' => false]);
    DB::table('observation_types')->insert([...array_diff_key($type, ['id' => true]), 'unit' => 'mEq/L']);

    expect(implode(' ', $this->handler->validateForPublish($this->draft)))->toContain('potassium|mmol/L')->toContain('potassium (mEq/L)');
});

it('lets a retired list keep its old lines', function (): void {
    $old = RuleSetFixtures::activeSet(RuleSetKind::CriticalValues);
    DB::table('observation_types')->where('code', 'potassium')->update(['is_active' => false]);

    expect(DB::table('critical_value_rules')->where('rule_set_id', $old)->count())->toBe(1);
});
