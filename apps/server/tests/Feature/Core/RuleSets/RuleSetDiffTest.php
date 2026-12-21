<?php

declare(strict_types=1);

use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use Illuminate\Support\Facades\DB;
use Tests\Support\RuleDataFixtures;
use Tests\Support\RuleSetFixtures;

/*
 * The diff a reviewer reads before submit and before publish (plan-WP-09 decision 21, spec/08 3.2): a version against
 * the active version of its kind, entry by entry through the handler's naturalKey: added, removed, and changed with
 * each field's old and new value. An entry that only moved in the order is not a change. A version that is live or
 * retired is compared with the version it replaced. The page is admin/rule-data/diff.
 */

beforeEach(function (): void {
    RuleDataFixtures::boot();
    foreach (['paracetamol', 'amoxicillin', 'morphine'] as $generic) {
        RuleDataFixtures::medicine($generic);
    }
    RuleDataFixtures::signIn(RuleDataFixtures::staff(['ML']), stepUp: true);
    $this->rules = app(RuleSetService::class);
    $this->medicine = fn (array $values): array => RuleDataFixtures::validEntry(RuleSetKind::MedicineRules, $values);

    // An active medicine rules version with paracetamol (O) and amoxicillin (A), published through the service.
    $this->activeMedicineRules = function (): RuleSet {
        $draft = $this->rules->createDraft(RuleSetKind::MedicineRules, 'v1', 'First');
        $this->rules->writeEntry($draft, null, ($this->medicine)(['generic_name' => 'paracetamol', 'list_tag' => 'O', 'applies_when' => '{}', 'on_violation' => 'allow', 'reason_en' => null]));
        $this->rules->writeEntry($draft, null, ($this->medicine)(['generic_name' => 'amoxicillin', 'list_tag' => 'A', 'applies_when' => '{"video_seconds_below":"setting"}', 'on_violation' => 'refuse', 'reason_en' => 'List A medicine: needs a video consult.']));
        $this->rules->submit($draft);

        return $this->rules->publish($draft);
    };
});

it('shows every entry as added when the kind has no active version yet', function (): void {
    $draft = $this->rules->createDraft(RuleSetKind::Helplines, 'First', 'note');
    $this->rules->writeEntry($draft, null, RuleDataFixtures::validEntry(RuleSetKind::Helplines));

    $diff = $this->rules->diff($draft);

    expect($diff->against)->toBeNull()
        ->and($diff->added)->toHaveCount(1)
        ->and($diff->added[0]['number'])->toBe('999')
        ->and($diff->removed)->toBe([])
        ->and($diff->changed)->toBe([]);
});

it('lists added, removed and changed entries against the active version by natural key', function (): void {
    $active = ($this->activeMedicineRules)();
    $draft = $this->rules->createDraft(RuleSetKind::MedicineRules, 'v2', 'Second', copyOf: $active);
    $handler = $this->rules->entries(RuleSetKind::MedicineRules);
    $byGeneric = collect($handler->rows($draft))->keyBy('generic_name');

    $this->rules->deleteEntry($draft, $byGeneric['paracetamol']['id']);
    $this->rules->writeEntry($draft, $byGeneric['amoxicillin']['id'], ($this->medicine)([
        'generic_name' => 'amoxicillin', 'list_tag' => 'A', 'applies_when' => '{"video_seconds_below":"setting"}', 'on_violation' => 'refuse',
        'reason_en' => 'List A: needs a video consult first.',
    ]));
    $this->rules->writeEntry($draft, null, ($this->medicine)(['generic_name' => 'morphine', 'list_tag' => 'blocked', 'applies_when' => '{}', 'on_violation' => 'refuse', 'reason_en' => 'Not allowed by telemedicine.']));

    $diff = $this->rules->diff($draft);

    expect($diff->against?->id)->toBe($active->id)
        ->and(array_column($diff->added, 'generic_name'))->toBe(['morphine'])
        ->and(array_column($diff->removed, 'generic_name'))->toBe(['paracetamol'])
        ->and($diff->changed)->toBe([[
            'naturalKey' => $handler->naturalKey(['generic_name' => 'amoxicillin', 'medicine_id' => null, 'list_tag' => 'A']),
            'fields' => [['field' => 'reason_en', 'old' => 'List A medicine: needs a video consult.', 'new' => 'List A: needs a video consult first.']],
        ]])
        ->and(array_key_exists('id', $diff->added[0]))->toBeFalse();
});

it('does not count an entry that only moved in the order, and names every field that changed', function (): void {
    $activeId = RuleSetFixtures::activeSet(RuleSetKind::DangerSigns, [
        ['code' => 'fits', 'label_en' => 'Fits', 'sort' => 1],
        ['code' => 'poisoning', 'label_en' => 'Poisoning', 'sort' => 2],
    ]);
    $draft = $this->rules->createDraft(RuleSetKind::DangerSigns, 'v2', 'Reordered', copyOf: RuleSet::query()->findOrFail($activeId));
    $rows = collect($this->rules->entries(RuleSetKind::DangerSigns)->rows($draft))->keyBy('code');
    $this->rules->reorderEntries($draft, [$rows['poisoning']['id'], $rows['fits']['id']]);
    $this->rules->writeEntry($draft, $rows['fits']['id'], [...array_diff_key($rows['fits'], ['id' => true]), 'label_en' => 'Fits or seizure', 'action' => 'duty_doctor_now']);

    $diff = $this->rules->diff($draft);

    expect($diff->added)->toBe([])
        ->and($diff->removed)->toBe([])
        ->and($diff->changed)->toHaveCount(1)
        ->and($diff->changed[0]['naturalKey'])->toBe('fits')
        ->and(array_column($diff->changed[0]['fields'], 'field'))->toEqualCanonicalizing(['label_en', 'action']);
});

it('compares a live version with the version it replaced', function (): void {
    $first = ($this->activeMedicineRules)();
    $draft = $this->rules->createDraft(RuleSetKind::MedicineRules, 'v2', 'Second', copyOf: $first);
    $this->rules->writeEntry($draft, null, ($this->medicine)(['generic_name' => 'morphine', 'list_tag' => 'blocked', 'applies_when' => '{}', 'on_violation' => 'refuse', 'reason_en' => 'Not allowed by telemedicine.']));
    $this->rules->submit($draft);
    $live = $this->rules->publish($draft);

    $diff = $this->rules->diff($live);

    expect($diff->against?->id)->toBe($first->id)
        ->and(array_column($diff->added, 'generic_name'))->toBe(['morphine'])
        ->and($diff->removed)->toBe([])
        ->and($diff->changed)->toBe([]);
});

it('sends the diff page of the contract (RuleSetDiffPageProps) to a reader', function (): void {
    $active = RuleSet::query()->findOrFail(RuleSetFixtures::activeSet(RuleSetKind::Helplines));
    $draft = $this->rules->createDraft(RuleSetKind::Helplines, 'v2', 'One more number', copyOf: $active);
    $this->rules->writeEntry($draft, null, RuleDataFixtures::validEntry(RuleSetKind::Helplines, ['name_en' => 'Health helpline', 'number' => '16263']));
    RuleDataFixtures::adminLogin(['CE']);

    $page = $this->withHeaders(RuleDataFixtures::inertia())->get(RuleDataFixtures::setUrl(RuleSetKind::Helplines, $draft->id, 'diff'))->assertOk()->json();

    expect($page['component'])->toBe('admin/rule-data/diff')
        ->and(array_keys($page['props']))->toContain('kind', 'set', 'against', 'added', 'removed', 'changed', 'actions')
        ->and($page['props']['set']['id'])->toBe($draft->id)
        ->and($page['props']['against']['id'])->toBe($active->id)
        ->and(array_column($page['props']['added'], 'number'))->toBe(['16263'])
        ->and($page['props']['removed'])->toBe([])
        ->and($page['props']['changed'])->toBe([])
        ->and($page['props']['actions'])->toBe(['back' => url(RuleDataFixtures::setUrl(RuleSetKind::Helplines, $draft->id))]);
    expect(DB::table('helplines')->where('rule_set_id', $draft->id)->count())->toBe(2);
});
