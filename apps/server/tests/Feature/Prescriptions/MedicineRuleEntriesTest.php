<?php

declare(strict_types=1);

use App\Core\Http\ListQuery;
use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetRefused;
use App\Core\RuleSets\RuleSetService;
use App\Modules\Prescriptions\RuleData\MedicineRuleEntries;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\RuleDataFixtures;

/*
 * The medicine rules entry handler (plan-WP-09 decisions 18 and 19, spec/08 3.4), registered by the Prescriptions
 * provider. A rule names a content of our list (trimmed and stored in lower case, the form naturalKey and the
 * checker use; plan-WP-17 decision 13) or one medicine, a list tag, a condition from the closed list with typed values, an outcome and, unless
 * it allows, an English reason. Medicine rules have no order of their own.
 */

beforeEach(function (): void {
    RuleDataFixtures::boot();
    $this->paracetamol = RuleDataFixtures::medicine('paracetamol');
    RuleDataFixtures::medicine('morphine');
    RuleDataFixtures::signIn(RuleDataFixtures::staff(['ML']), stepUp: true);
    $this->rules = app(RuleSetService::class);
    $this->draft = $this->rules->createDraft(RuleSetKind::MedicineRules, 'Medicine rules', 'Test list');
    $this->entry = fn (array $values = []): array => RuleDataFixtures::validEntry(RuleSetKind::MedicineRules, $values);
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
    $handler = $this->rules->entries(RuleSetKind::MedicineRules);

    expect($handler)->toBeInstanceOf(MedicineRuleEntries::class)
        ->and($handler->kind())->toBe(RuleSetKind::MedicineRules)
        ->and($handler->columns())->toBe(['generic_name', 'medicine_id', 'list_tag', 'applies_when', 'on_violation', 'reason_en', 'reason_bn', 'note'])
        ->and(array_keys($handler->columnTypes()))->toBe($handler->columns())
        ->and($handler->columnTypes()['list_tag'])->toBe(['type' => 'enum', 'allowed' => ['O', 'A', 'B1', 'B2', 'blocked']])
        ->and($handler->ordered())->toBeFalse();
});

it('adds a rule on a generic, stored trimmed and in lower case, and changes it', function (): void {
    $id = $this->rules->writeEntry($this->draft, null, ($this->entry)(['generic_name' => '  Paracetamol ']));

    $row = DB::table('medicine_rules')->where('id', $id)->first();
    expect($row->generic_name)->toBe('paracetamol')
        ->and($row->match_type)->toBe('generic')
        ->and($row->medicine_id)->toBeNull()
        ->and(json_decode((string) $row->applies_when, true))->toBe(['label_not' => 'follow_up']);

    $this->rules->writeEntry($this->draft, $id, ($this->entry)(['on_violation' => 'refuse', 'reason_en' => 'Only in a follow-up.']));

    expect(DB::table('medicine_rules')->where('id', $id)->value('on_violation'))->toBe('refuse')
        ->and(DB::table('medicine_rules')->where('rule_set_id', $this->draft->id)->count())->toBe(1)
        ->and(RuleDataFixtures::audits($this->draft->id))->toContain('rule_set.entry_added', 'rule_set.entry_changed');
});

it('takes a content that exists only in a mixture, and names one that no medicine has any more', function (): void {
    RuleDataFixtures::medicine('amoxicillin + clavulanic acid');

    expect($this->rules->writeEntry($this->draft, null, ($this->entry)(['generic_name' => 'Clavulanic Acid'])))->toBeString()
        ->and(($this->errors)(fn () => $this->rules->writeEntry($this->draft, null, ($this->entry)(['generic_name' => 'amoxicillin + clavulanic acid']))))->toContain('generic_name');
});

it('is not published while a content of an active medicine has no rule', function (): void {
    RuleDataFixtures::medicine('amoxicillin + clavulanic acid');
    $handler = $this->rules->entries(RuleSetKind::MedicineRules);
    foreach (['paracetamol', 'amoxicillin'] as $name) {
        $this->rules->writeEntry($this->draft, null, ($this->entry)(['generic_name' => $name]));
    }

    // Morphine is never written, so nobody has to say what is allowed.
    expect($handler->validateForPublish($this->draft->refresh()))->toBe(['1 contents of the medicine list have no rule yet: clavulanic acid.']);

    $this->rules->writeEntry($this->draft, null, ($this->entry)(['generic_name' => 'clavulanic acid']));
    expect($handler->validateForPublish($this->draft->refresh()))->toBe([]);
});

it('adds a rule on one medicine', function (): void {
    $id = $this->rules->writeEntry($this->draft, null, ($this->entry)(['generic_name' => null, 'medicine_id' => $this->paracetamol, 'list_tag' => 'blocked', 'applies_when' => '', 'on_violation' => 'refuse', 'reason_en' => 'Not allowed.']));

    $row = DB::table('medicine_rules')->where('id', $id)->first();
    expect($row->match_type)->toBe('medicine')
        ->and($row->medicine_id)->toBe($this->paracetamol)
        ->and($row->generic_name)->toBeNull()
        ->and($row->applies_when)->toBe('{}');
});

it('accepts every condition of the closed list with its typed value', function (string $when): void {
    $id = $this->rules->writeEntry($this->draft, null, ($this->entry)(['applies_when' => $when]));

    expect(json_decode((string) DB::table('medicine_rules')->where('id', $id)->value('applies_when'), true))->toBe(json_decode($when, true));
})->with([
    '{"mode":"video"}', '{"mode":"audio"}', '{"video_seconds_below":"setting"}', '{"video_seconds_below":120}',
    '{"label":"first"}', '{"label_not":"bmdc_follow_up"}', '{"requires_prior_rx_days":180}', '{"age_below":12}',
    '{"age_at_least":65}', '{"pregnancy":true}', '{"max_days":7}', '{"weekly_only":true}', '{"age_below":18,"label_not":"follow_up"}', '{}',
]);

it('refuses a rule that breaks the medicine rule data rules, naming the field', function (array $values, string $field): void {
    expect(($this->errors)(fn () => $this->rules->writeEntry($this->draft, null, ($this->entry)($values))))->toContain($field)
        ->and(DB::table('medicine_rules')->where('rule_set_id', $this->draft->id)->count())->toBe(0);
})->with([
    'a content that is not on the list' => [['generic_name' => 'paracetamoll'], 'generic_name'],
    'neither a generic nor a medicine' => [['generic_name' => null], 'generic_name'],
    'both a generic and a medicine' => [['medicine_id' => '019b1000-0000-7000-8000-00000000abcd'], 'medicine_id'],
    'a medicine that does not exist' => [['generic_name' => null, 'medicine_id' => '019b1000-0000-7000-8000-00000000abcd'], 'medicine_id'],
    'a list tag outside the list' => [['list_tag' => 'C'], 'list_tag'],
    'an outcome outside the list' => [['on_violation' => 'block'], 'on_violation'],
    'a blocked rule that only warns' => [['list_tag' => 'blocked', 'on_violation' => 'warn'], 'on_violation'],
    'no English reason for a warning' => [['reason_en' => null], 'reason_en'],
    'a condition outside the closed list' => [['applies_when' => '{"weight_below":40}'], 'applies_when'],
    'a condition that is a list' => [['applies_when' => '[1,2]'], 'applies_when'],
    'a condition that is not JSON' => [['applies_when' => 'label_not=follow_up'], 'applies_when'],
    'a mode outside the list' => [['applies_when' => '{"mode":"chat"}'], 'applies_when'],
    'a label outside the list' => [['applies_when' => '{"label":"second"}'], 'applies_when'],
    'video seconds that are words' => [['applies_when' => '{"video_seconds_below":"soon"}'], 'applies_when'],
    'an age that is text' => [['applies_when' => '{"age_below":"12"}'], 'applies_when'],
    'a label no consult can have' => [['applies_when' => '{"label":"report_follow_up"}'], 'applies_when'],
    'weekly_only that is switched off' => [['applies_when' => '{"weekly_only":false}'], 'applies_when'],
    'pregnancy that is not true or false' => [['applies_when' => '{"pregnancy":"yes"}'], 'applies_when'],
    'days below one' => [['applies_when' => '{"max_days":0}'], 'applies_when'],
    'a reason longer than 500 characters' => [['reason_en' => str_repeat('a', 501)], 'reason_en'],
]);

it('refuses a second rule on the same generic and list tag with words, not a database error', function (): void {
    $this->rules->writeEntry($this->draft, null, ($this->entry)());

    expect(($this->errors)(fn () => $this->rules->writeEntry($this->draft, null, ($this->entry)(['generic_name' => 'PARACETAMOL']))))->toContain('generic_name');
});

it('removes a rule, and refuses an order because medicine rules have none', function (): void {
    $id = $this->rules->writeEntry($this->draft, null, ($this->entry)());

    expect(fn () => $this->rules->reorderEntries($this->draft, [$id]))->toThrow(RuleSetRefused::class, 'no order');

    $this->rules->deleteEntry($this->draft, $id);
    expect(DB::table('medicine_rules')->where('rule_set_id', $this->draft->id)->count())->toBe(0)
        ->and(RuleDataFixtures::audits($this->draft->id))->toContain('rule_set.entry_removed');
});

it('refuses a write into a draft of another kind, and an entry of another draft', function (): void {
    $id = $this->rules->writeEntry($this->draft, null, ($this->entry)());
    $other = $this->rules->createDraft(RuleSetKind::MedicineRules, 'Other', 'note');
    $helplines = $this->rules->createDraft(RuleSetKind::Helplines, 'Helplines', 'note');
    $handler = $this->rules->entries(RuleSetKind::MedicineRules);

    expect(fn () => $handler->write($helplines, null, ['generic_name' => 'paracetamol', 'medicine_id' => null, 'list_tag' => 'O', 'applies_when' => [], 'on_violation' => 'allow', 'reason_en' => null, 'reason_bn' => null, 'note' => null]))
        ->toThrow(RuleSetRefused::class, 'helplines')
        ->and(fn () => $this->rules->deleteEntry($other, $id))->toThrow(RuleSetRefused::class)
        ->and(DB::table('medicine_rules')->where('id', $id)->exists())->toBeTrue();
});

it('lists the rules a page at a time with a search, and gives each as the cells of its columns', function (): void {
    $this->rules->writeEntry($this->draft, null, ($this->entry)(['generic_name' => 'paracetamol', 'list_tag' => 'O', 'applies_when' => '{}', 'on_violation' => 'allow', 'reason_en' => null]));
    $this->rules->writeEntry($this->draft, null, ($this->entry)(['generic_name' => 'morphine', 'list_tag' => 'blocked', 'applies_when' => '{}', 'on_violation' => 'refuse', 'reason_en' => 'Not allowed by telemedicine.']));
    $handler = $this->rules->entries(RuleSetKind::MedicineRules);

    $all = $handler->list(RuleSet::query()->findOrFail($this->draft->id), ListQuery::from(Request::create('/x')));
    $found = $handler->list($this->draft, ListQuery::from(Request::create('/x', 'GET', ['filter' => ['q' => 'MORPH']])));

    expect($all->meta['total'])->toBe(2)
        ->and(array_keys($all->data[0]))->toBe(['id', ...$handler->columns()])
        ->and($all->data[0]['generic_name'])->toBe('paracetamol')
        ->and($all->data[0]['applies_when'])->toBe('{}')
        ->and(array_column($found->data, 'generic_name'))->toBe(['morphine'])
        ->and($handler->naturalKey($all->data[1]))->toBe($handler->naturalKey(['generic_name' => 'morphine', 'medicine_id' => null, 'list_tag' => 'blocked']))
        ->and($handler->naturalKey($all->data[1]))->not->toBe($handler->naturalKey(['generic_name' => 'morphine', 'medicine_id' => null, 'list_tag' => 'A']));
});
