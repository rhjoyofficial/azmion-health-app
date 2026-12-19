<?php

declare(strict_types=1);

use App\Core\Database\Casts\PgArray;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetRefused;
use App\Core\RuleSets\RuleSetService;
use App\Modules\Support\RuleData\DangerSignEntries;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\RuleDataFixtures;

/*
 * The danger signs entry handler (plan-WP-09 decisions 18 and 19, spec/08 3.5), registered by the Support provider:
 * a code unique in the version, both labels, who it applies to, the action, and at least one AI trigger phrase in each
 * language (written as one cell, phrases split on "|"). The list has an order: a new sign goes last, and a reorder
 * names every sign of the draft.
 */

beforeEach(function (): void {
    RuleDataFixtures::boot();
    RuleDataFixtures::signIn(RuleDataFixtures::staff(['ML']), stepUp: true);
    $this->rules = app(RuleSetService::class);
    $this->draft = $this->rules->createDraft(RuleSetKind::DangerSigns, 'Danger signs', 'Test list');
    $this->entry = fn (array $values = []): array => RuleDataFixtures::validEntry(RuleSetKind::DangerSigns, $values);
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
    $handler = $this->rules->entries(RuleSetKind::DangerSigns);

    expect($handler)->toBeInstanceOf(DangerSignEntries::class)
        ->and($handler->columns())->toBe(['code', 'label_bn', 'label_en', 'applies_to', 'action', 'ai_trigger_phrases_bn', 'ai_trigger_phrases_en'])
        ->and($handler->columnTypes()['action'])->toBe(['type' => 'enum', 'allowed' => ['emergency_first', 'duty_doctor_now']])
        ->and($handler->ordered())->toBeTrue();
});

it('adds a sign with its phrases split, trimmed and without empty ones, and gives them back as one cell', function (): void {
    $id = $this->rules->writeEntry($this->draft, null, ($this->entry)(['ai_trigger_phrases_en' => ' chest pain |  | chest pressure ']));

    $row = DB::table('danger_signs')->where('id', $id)->first();
    expect(PgArray::parse((string) $row->ai_trigger_phrases_en))->toBe(['chest pain', 'chest pressure'])
        ->and(PgArray::parse((string) $row->ai_trigger_phrases_bn))->toBe(['বুকে ব্যথা', 'বুকে চাপ'])
        ->and((int) $row->sort)->toBe(1)
        ->and($this->rules->entries(RuleSetKind::DangerSigns)->rows($this->draft)[0]['ai_trigger_phrases_en'])->toBe('chest pain | chest pressure');
});

it('refuses a sign that breaks the danger sign rules, naming the field', function (array $values, string $field): void {
    expect(($this->errors)(fn () => $this->rules->writeEntry($this->draft, null, ($this->entry)($values))))->toContain($field);
})->with([
    'no Bangla phrase' => [['ai_trigger_phrases_bn' => ' | '], 'ai_trigger_phrases_bn'],
    'no English phrase' => [['ai_trigger_phrases_en' => null], 'ai_trigger_phrases_en'],
    'no Bangla label' => [['label_bn' => ''], 'label_bn'],
    'no English label' => [['label_en' => null], 'label_en'],
    'who it applies to outside the list' => [['applies_to' => 'teen'], 'applies_to'],
    'an action outside the list' => [['action' => 'call_999'], 'action'],
    'a code with spaces' => [['code' => 'chest pain'], 'code'],
    'no code' => [['code' => ''], 'code'],
]);

it('refuses a second sign with the same code in the version, and allows it in another version', function (): void {
    $this->rules->writeEntry($this->draft, null, ($this->entry)());

    expect(($this->errors)(fn () => $this->rules->writeEntry($this->draft, null, ($this->entry)(['label_en' => 'Chest pain again']))))->toContain('code');

    $other = $this->rules->createDraft(RuleSetKind::DangerSigns, 'Other', 'note');
    expect($this->rules->writeEntry($other, null, ($this->entry)()))->toBeString();
});

it('changes a sign without moving it, keeps a changed code unique, and removes one', function (): void {
    $first = $this->rules->writeEntry($this->draft, null, ($this->entry)(['code' => 'fits']));
    $second = $this->rules->writeEntry($this->draft, null, ($this->entry)(['code' => 'poisoning']));

    $this->rules->writeEntry($this->draft, $first, ($this->entry)(['code' => 'fits', 'label_en' => 'Fits or seizure']));
    expect(DB::table('danger_signs')->where('id', $first)->first(['label_en', 'sort']))->toEqual((object) ['label_en' => 'Fits or seizure', 'sort' => 1])
        ->and(($this->errors)(fn () => $this->rules->writeEntry($this->draft, $first, ($this->entry)(['code' => 'poisoning']))))->toContain('code');

    $this->rules->deleteEntry($this->draft, $second);
    expect(DB::table('danger_signs')->where('rule_set_id', $this->draft->id)->pluck('id')->all())->toBe([$first]);
});

it('puts a new sign last and reorders the list as given, naming every sign of the draft', function (): void {
    $ids = array_map(fn (string $code): string => $this->rules->writeEntry($this->draft, null, ($this->entry)(['code' => $code])), ['fits', 'poisoning', 'severe_burn']);
    $order = fn (): array => DB::table('danger_signs')->where('rule_set_id', $this->draft->id)->orderBy('sort')->pluck('code')->all();
    expect($order())->toBe(['fits', 'poisoning', 'severe_burn']);

    $this->rules->reorderEntries($this->draft, [$ids[2], $ids[0], $ids[1]]);

    expect($order())->toBe(['severe_burn', 'fits', 'poisoning'])
        ->and(RuleDataFixtures::audits($this->draft->id))->toContain('rule_set.entries_reordered')
        ->and(fn () => $this->rules->reorderEntries($this->draft, [$ids[0], $ids[1]]))->toThrow(RuleSetRefused::class, 'every entry')
        ->and(fn () => $this->rules->reorderEntries($this->draft, [$ids[0], $ids[1], $ids[1]]))->toThrow(RuleSetRefused::class, 'every entry')
        ->and($order())->toBe(['severe_burn', 'fits', 'poisoning']);
});

it('keys a sign by its code for the diff', function (): void {
    expect($this->rules->entries(RuleSetKind::DangerSigns)->naturalKey(['code' => 'fits', 'label_en' => 'x']))->toBe('fits');
});
