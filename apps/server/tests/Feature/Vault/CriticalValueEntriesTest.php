<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetRefused;
use App\Core\RuleSets\RuleSetService;
use App\Modules\Vault\RuleData\CriticalValueEntries;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\RuleDataFixtures;

/*
 * The critical values entry handler (plan-WP-09 decisions 18 and 19, spec/08 3.7), registered by the Vault provider:
 * a value code and its unit (one entry per code and unit in a version), at least one limit, the low limit below the
 * high one, numbers that fit numeric(14,4), and the message in Bangla and English. The list has no order of its own.
 */

beforeEach(function (): void {
    RuleDataFixtures::boot();
    RuleDataFixtures::signIn(RuleDataFixtures::staff(['ML']), stepUp: true);
    $this->rules = app(RuleSetService::class);
    $this->draft = $this->rules->createDraft(RuleSetKind::CriticalValues, 'Critical values', 'Test list');
    $this->entry = fn (array $values = []): array => RuleDataFixtures::validEntry(RuleSetKind::CriticalValues, $values);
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
    $handler = $this->rules->entries(RuleSetKind::CriticalValues);

    expect($handler)->toBeInstanceOf(CriticalValueEntries::class)
        ->and($handler->columns())->toBe(['code', 'unit', 'low_critical', 'high_critical', 'message_bn', 'message_en'])
        ->and($handler->columnTypes()['low_critical'])->toBe(['type' => 'number', 'allowed' => null])
        ->and($handler->ordered())->toBeFalse();
});

it('adds a value with one or both limits, and gives the limits back as they are stored', function (): void {
    $both = $this->rules->writeEntry($this->draft, null, ($this->entry)());
    $lowOnly = $this->rules->writeEntry($this->draft, null, ($this->entry)(['code' => 'haemoglobin', 'unit' => 'g/dL', 'low_critical' => '7', 'high_critical' => null]));

    $rows = collect($this->rules->entries(RuleSetKind::CriticalValues)->rows($this->draft))->keyBy('id');
    expect($rows[$both]['low_critical'])->toBe('2.8000')
        ->and($rows[$both]['high_critical'])->toBe('6.0000')
        ->and($rows[$lowOnly]['low_critical'])->toBe('7.0000')
        ->and($rows[$lowOnly]['high_critical'])->toBeNull();
});

it('refuses a value that breaks the critical value rules, naming the field', function (array $values, string $field): void {
    expect(($this->errors)(fn () => $this->rules->writeEntry($this->draft, null, ($this->entry)($values))))->toContain($field)
        ->and(DB::table('critical_value_rules')->where('rule_set_id', $this->draft->id)->count())->toBe(0);
})->with([
    'no limit at all' => [['low_critical' => null, 'high_critical' => null], 'low_critical'],
    'the low limit above the high one' => [['low_critical' => '7', 'high_critical' => '6'], 'low_critical'],
    'equal limits' => [['low_critical' => '6', 'high_critical' => '6'], 'low_critical'],
    'a limit that is a word' => [['high_critical' => 'high'], 'high_critical'],
    'a limit with five decimals' => [['high_critical' => '6.00001'], 'high_critical'],
    'a limit too large for the column' => [['high_critical' => '123456789012'], 'high_critical'],
    'no unit' => [['unit' => ''], 'unit'],
    'no Bangla message' => [['message_bn' => null], 'message_bn'],
    'no English message' => [['message_en' => ''], 'message_en'],
    'no code' => [['code' => null], 'code'],
]);

it('refuses a second entry for the same code and unit, and takes the same code in another unit', function (): void {
    $this->rules->writeEntry($this->draft, null, ($this->entry)());

    expect(($this->errors)(fn () => $this->rules->writeEntry($this->draft, null, ($this->entry)(['low_critical' => '2.5']))))->toContain('code')
        ->and($this->rules->writeEntry($this->draft, null, ($this->entry)(['unit' => 'mEq/L'])))->toBeString();
});

it('changes and removes a value of the draft, and refuses an order because the list has none', function (): void {
    $id = $this->rules->writeEntry($this->draft, null, ($this->entry)());

    $this->rules->writeEntry($this->draft, $id, ($this->entry)(['high_critical' => '6.5']));
    expect(DB::table('critical_value_rules')->where('id', $id)->value('high_critical'))->toBe('6.5000')
        ->and(fn () => $this->rules->reorderEntries($this->draft, [$id]))->toThrow(RuleSetRefused::class, 'no order');

    $this->rules->deleteEntry($this->draft, $id);
    expect(DB::table('critical_value_rules')->where('rule_set_id', $this->draft->id)->count())->toBe(0);
});

it('keys a value by its code and unit for the diff', function (): void {
    $handler = $this->rules->entries(RuleSetKind::CriticalValues);

    expect($handler->naturalKey(['code' => 'potassium', 'unit' => 'mmol/L']))->toBe('potassium|mmol/L')
        ->and($handler->naturalKey(['code' => 'potassium', 'unit' => 'mEq/L']))->not->toBe($handler->naturalKey(['code' => 'potassium', 'unit' => 'mmol/L']));
});
