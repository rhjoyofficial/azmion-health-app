<?php

declare(strict_types=1);

use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetRefused;
use App\Core\RuleSets\RuleSetService;
use App\Core\RuleSets\RuleSetStatus;
use Illuminate\Support\Facades\DB;
use Tests\Support\RuleDataFixtures;
use Tests\Support\RuleSetFixtures;

/*
 * What a publish checks (plan-WP-09 decisions 16, 17 and 18), after the set's row is held: the version has entries,
 * helplines carry the national 999 row, and every entry passes its kind's rules again (an entry may have come in by a
 * copy of an older version, by sample data or straight into the table, and the medicine list may have changed since).
 * A refused publish names each problem and leaves the version in review. The database checks the floor again
 * (rule_sets_publish_guard; Wp09SchemaTest). A copy of the active version starts a new draft with every entry; a
 * version sent back never keeps a review.
 */

beforeEach(function (): void {
    $this->clock = RuleDataFixtures::boot();
    RuleDataFixtures::medicine('paracetamol');
    RuleDataFixtures::signIn(RuleDataFixtures::staff(['ML']), stepUp: true);
    $this->rules = app(RuleSetService::class);

    // A draft of $kind with these raw entries (each the fixture's default entry with the values over it), in review.
    $this->inReview = function (RuleSetKind $kind, array $entries): RuleSet {
        $id = RuleSetFixtures::draft($kind);
        foreach ($entries as $values) {
            RuleSetFixtures::entry($kind, $id, $values);
        }
        // An empty version stays empty; any other has the lines its kind must have.
        $entries === [] || RuleDataFixtures::restOfTheList($kind, $id);
        DB::table('rule_sets')->where('id', $id)->update(['status' => 'in_review']);

        return RuleSet::query()->findOrFail($id);
    };

    // The problems a refused publish names (the test fails when the publish passes).
    $this->problems = function (RuleSet $set): array {
        try {
            $this->rules->publish($set);
        } catch (RuleSetRefused $refused) {
            expect($refused->getMessage())->toContain('cannot be published')
                ->and(RuleSet::query()->findOrFail($set->id)->status)->toBe(RuleSetStatus::InReview);

            return $refused->problems;
        }

        throw new RuntimeException('the publish passed');
    };
});

it('refuses an empty version with words, before the database would', function (RuleSetKind $kind): void {
    $problems = ($this->problems)(($this->inReview)($kind, []));

    expect(implode(' ', $problems))->toContain('no entries');
})->with(RuleSetKind::cases());

it('refuses helplines without the national 999 row; a 999 on a district does not count', function (): void {
    $district = (string) DB::table('areas')->where('code', '1004')->value('id');

    $problems = ($this->problems)(($this->inReview)(RuleSetKind::Helplines, [
        ['number' => '16263'],
        ['number' => '999', 'scope' => 'district', 'area_id' => $district],
    ]));

    expect(implode(' ', $problems))->toContain('999');
});

it('checks every entry against its kind again, and names the entry that fails', function (RuleSetKind $kind, array $bad, string $key, string $field): void {
    // One good entry beside the bad one (the fixture's medicine rule names a generic that is not on the list).
    $good = $kind === RuleSetKind::MedicineRules ? ['generic_name' => 'paracetamol'] : [];
    $set = ($this->inReview)($kind, [$good, $bad]);

    $problems = ($this->problems)($set);

    expect($problems)->toHaveCount(1)
        ->and($problems[0])->toContain($key)
        ->and($problems[0])->toContain($field);
})->with([
    'a generic that is not on the medicine list' => [RuleSetKind::MedicineRules, ['generic_name' => 'paracetamoll', 'list_tag' => 'A'], 'paracetamoll', 'generic_name'],
    'a condition outside the closed list' => [RuleSetKind::MedicineRules, ['generic_name' => 'paracetamol', 'list_tag' => 'B2', 'applies_when' => '{"colour":"red"}', 'on_violation' => 'warn', 'reason_en' => 'x'], 'paracetamol', 'applies_when'],
    'a danger sign with no Bangla trigger phrase' => [RuleSetKind::DangerSigns, ['code' => 'fits', 'ai_trigger_phrases_bn' => '{}'], 'fits', 'ai_trigger_phrases_bn'],
    'a critical value with an empty English message' => [RuleSetKind::CriticalValues, ['code' => 'glucose', 'message_en' => ''], 'glucose', 'message_en'],
    'a helpline number with letters' => [RuleSetKind::Helplines, ['number' => 'Sample 0448-000000', 'scope' => 'national'], 'Sample 0448-000000', 'number'],
    'a hospital with an empty English name' => [RuleSetKind::Hospitals, ['name_en' => '', 'name_bn' => 'নমুনা'], '', 'name_en'],
]);

it('refuses a medicine list with a content that came in after the draft was written and has no rule', function (): void {
    RuleDataFixtures::medicine('amoxicillin');
    $draft = $this->rules->createDraft(RuleSetKind::MedicineRules, 'List', 'note');
    $this->rules->writeEntry($draft, null, RuleDataFixtures::validEntry(RuleSetKind::MedicineRules, ['generic_name' => 'amoxicillin']));
    $this->rules->submit($draft);

    RuleDataFixtures::medicine('ibuprofen');

    expect(implode(' ', ($this->problems)($draft->refresh())))->toContain('ibuprofen')->not->toContain('amoxicillin');
});

it('publishes a valid version, retires the one before and records the sample mode', function (): void {
    $first = RuleSetFixtures::activeSet(RuleSetKind::CriticalValues);
    $set = ($this->inReview)(RuleSetKind::CriticalValues, RuleDataFixtures::everyDangerEntry());

    $published = $this->rules->publish($set);

    expect($published->status)->toBe(RuleSetStatus::Active)
        ->and($published->sample_mode)->toBeTrue()
        ->and(RuleSet::query()->findOrFail($first)->status)->toBe(RuleSetStatus::Retired)
        ->and($this->rules->pin(RuleSetKind::CriticalValues))->toBe($set->id);
});

it('starts a draft as a copy of the active version, with every entry and the version it came from', function (RuleSetKind $kind): void {
    $two = match ($kind) {
        RuleSetKind::CriticalValues => [['code' => 'glucose'], ['code' => 'potassium']],
        RuleSetKind::Helplines => [[], ['name_en' => 'Health helpline', 'number' => '16263', 'sort' => 2]],
        RuleSetKind::Hospitals => [[], ['name_en' => 'Second Health Complex', 'sort' => 2]],
        RuleSetKind::DangerSigns => [[], ['sort' => 2]],
        RuleSetKind::HelperTopics => [[], ['sort' => 2]],
        RuleSetKind::MedicineRules, RuleSetKind::MedicineExplanations => [[], []],
    };
    $active = RuleSet::query()->findOrFail(RuleSetFixtures::activeSet($kind, $two));
    $table = RuleSetFixtures::entryTable($kind);
    $withoutIds = fn (array $rows): array => array_map(fn (array $row): array => array_diff_key($row, ['id' => true]), $rows);

    $copy = $this->rules->createDraft($kind, 'Next list', 'Copied to change two rows', copyOf: $active);
    $handler = $this->rules->entries($kind);

    expect($copy->status)->toBe(RuleSetStatus::Draft)
        ->and($copy->copied_from_id)->toBe($active->id)
        ->and(DB::table($table)->where('rule_set_id', $copy->id)->count())->toBeGreaterThanOrEqual(2)
        ->and(DB::table($table)->where('rule_set_id', $copy->id)->count())->toBe(DB::table($table)->where('rule_set_id', $active->id)->count())
        ->and($withoutIds($handler->rows($copy)))->toBe($withoutIds($handler->rows($active)))
        ->and(array_intersect(array_column($handler->rows($copy), 'id'), array_column($handler->rows($active), 'id')))->toBe([]);
})->with(RuleSetKind::cases());

it('refuses a copy of a version of another kind', function (): void {
    $helplines = RuleSet::query()->findOrFail(RuleSetFixtures::activeSet(RuleSetKind::Helplines));

    expect(fn () => $this->rules->createDraft(RuleSetKind::Hospitals, 'x', 'y', copyOf: $helplines))->toThrow(RuleSetRefused::class, 'cannot copy')
        ->and(DB::table('rule_sets')->where('kind', 'hospitals')->count())->toBe(0);
});

it('writes entries only into a draft: an in-review version is frozen until it is sent back', function (): void {
    $set = ($this->inReview)(RuleSetKind::DangerSigns, [['code' => 'fits']]);
    $entryId = (string) DB::table('danger_signs')->where('rule_set_id', $set->id)->value('id');

    expect(fn () => $this->rules->writeEntry($set, null, RuleDataFixtures::validEntry(RuleSetKind::DangerSigns)))->toThrow(RuleSetRefused::class, 'is in_review, not draft')
        ->and(fn () => $this->rules->deleteEntry($set, $entryId))->toThrow(RuleSetRefused::class, 'is in_review, not draft')
        ->and(fn () => $this->rules->import($set, "code\nx\n"))->toThrow(RuleSetRefused::class, 'is in_review, not draft');

    $back = $this->rules->sendBack($set, 'Add the burn sign');
    expect($back->status)->toBe(RuleSetStatus::Draft)
        ->and($back->reviewed_by)->toBeNull()
        ->and($back->published_by)->toBeNull()
        ->and($back->published_at)->toBeNull()
        ->and($this->rules->lastSendBackReason($back))->toBe('Add the burn sign')
        ->and($this->rules->writeEntry($back, null, RuleDataFixtures::validEntry(RuleSetKind::DangerSigns, ['code' => 'severe_burn'])))->toBeString();
});

it('keeps the change note when a submit brings none, and takes a new one when it does', function (): void {
    $draft = $this->rules->createDraft(RuleSetKind::Hospitals, 'Hospitals', 'First note');

    expect($this->rules->submit($draft)->change_note)->toBe('First note');

    $this->rules->sendBack($draft, 'Two missing');
    expect($this->rules->submit($draft, '  Two hospitals added  ')->change_note)->toBe('Two hospitals added');
});
