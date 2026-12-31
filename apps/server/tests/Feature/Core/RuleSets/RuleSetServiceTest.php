<?php

declare(strict_types=1);

use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\NoActiveRuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetRefused;
use App\Core\RuleSets\RuleSetService;
use App\Core\RuleSets\RuleSetStatus;
use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Support\PermissionKeys;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\FactorsFixtures;
use Tests\Support\RuleDataFixtures;
use Tests\Support\RuleSetFixtures;

beforeEach(function (): void {
    // A serializing store (CLAUDE.md trap), in a folder of its own. The cache itself is proven with real commits in
    // tests/Feature/Schema/Concurrency/RuleSetCacheCommittedTest.php (plan-WP-09 decision 5b); the cases here hold the
    // behaviour.
    $this->cacheDir = storage_path('framework/cache/test-rule-sets-'.bin2hex(random_bytes(4)));
    config(['cache.default' => 'file', 'cache.stores.file.path' => $this->cacheDir]);

    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);

    $this->author = User::factory()->create();
    $this->reviewer = User::factory()->create();
    $this->actingAs($this->author);
    // WP-07 group B: set() now checks the edit permission and the step-up itself; these tests are about other things.
    // WP-09 (decision 14): the rule set steps check admin.clinical_rules.manage and, on publish, the step-up as well;
    // the step-up gate of allowSettings() is always fresh, and both people hold the manage key.
    FactorsFixtures::allowSettings();
    FactorsFixtures::permissions([...PermissionKeys::all(), RuleSetService::MANAGE]);
    // Decision 18: a medicine rule names a generic of the medicine list.
    RuleDataFixtures::medicine('paracetamol');
    $this->ruleSets = app(RuleSetService::class);

    // Draft (with one entry: an empty list is never published, plan-WP-09 decision 17), submit and (as whoever is
    // signed in) publish one version.
    $this->publishNew = function (RuleSetKind $kind, ?User $publisher = null): RuleSet {
        $this->actingAs($this->author);
        $draft = $this->ruleSets->createDraft($kind, 'Sample list', 'First list for tests');
        RuleSetFixtures::entry($kind, $draft->id, ruleSetServiceEntry($kind));
        RuleDataFixtures::restOfTheList($kind, $draft->id);
        $this->ruleSets->submit($draft);
        $this->actingAs($publisher ?? $this->author);

        return $this->ruleSets->publish($draft);
    };
});

afterEach(function (): void {
    File::deleteDirectory($this->cacheDir);
});

/** Turn sample mode off while no sample version is active (spec/08 check 11 allows it then). */
function switchSampleModeOff(): void
{
    app(SettingsService::class)->set('system.sample_mode', false, SettingScope::global(), 'Real medical lead named');
}

/**
 * The values over the fixture entry of $kind that make it publishable through the service (plan-WP-09 decision 18):
 * a medicine rule names a generic of the medicine list.
 *
 * @return array<string, mixed>
 */
function ruleSetServiceEntry(RuleSetKind $kind): array
{
    return $kind === RuleSetKind::MedicineRules ? ['generic_name' => 'paracetamol'] : [];
}

it('has no active version before the first publish, and refuses to pin one', function (): void {
    expect(fn () => $this->ruleSets->active(RuleSetKind::DangerSigns))->toThrow(NoActiveRuleSet::class, 'danger_signs')
        ->and(fn () => $this->ruleSets->pin(RuleSetKind::DangerSigns))->toThrow(NoActiveRuleSet::class);
});

it('lets one person write and publish in sample mode, and the version says so (RT-14)', function (): void {
    $set = ($this->publishNew)(RuleSetKind::MedicineRules);

    $active = $this->ruleSets->active(RuleSetKind::MedicineRules);
    expect($active->id)->toBe($set->id)
        ->and($active->versionNo)->toBe(1)
        ->and($active->sampleMode)->toBeTrue()
        ->and($this->ruleSets->pin(RuleSetKind::MedicineRules))->toBe($set->id);

    $row = RuleSet::query()->findOrFail($set->id);
    expect($row->status)->toBe(RuleSetStatus::Active)
        ->and($row->sample_mode)->toBeTrue()
        ->and($row->created_by)->toBe($this->author->id)
        ->and($row->published_by)->toBe($this->author->id)
        ->and($row->published_at?->toIso8601String())->toBe('2027-01-15T06:00:00+00:00');

    expect(DB::table('audit_logs')->where('subject_id', $set->id)->orderBy('occurred_at')->orderBy('id')->pluck('action')->all())
        ->toBe(['rule_set.created', 'rule_set.submitted', 'rule_set.published']);
});

it('retires the old version on publish, so new records pin the new one and old records keep theirs', function (): void {
    $first = ($this->publishNew)(RuleSetKind::Helplines);
    $pinnedByOldRecord = $this->ruleSets->pin(RuleSetKind::Helplines);

    $this->clock->advance('1 day');
    $second = $this->ruleSets->createDraft(RuleSetKind::Helplines, 'Fixed numbers', 'Two numbers corrected', copyOf: $first);
    // Since WP-09 the copy brings the entries of $first (decision 12); one more number is added.
    RuleSetFixtures::entry(RuleSetKind::Helplines, $second->id, ['name_en' => 'Health helpline', 'number' => '16263', 'sort' => 2]);
    $this->ruleSets->submit($second);
    $this->ruleSets->publish($second);

    expect($pinnedByOldRecord)->toBe($first->id)
        ->and($this->ruleSets->pin(RuleSetKind::Helplines))->toBe($second->id)
        ->and($this->ruleSets->active(RuleSetKind::Helplines)->versionNo)->toBe(2)
        ->and(RuleSet::query()->findOrFail($first->id)->status)->toBe(RuleSetStatus::Retired)
        ->and(RuleSet::query()->findOrFail($second->id)->copied_from_id)->toBe($first->id)
        // Kinds are independent.
        ->and(fn () => $this->ruleSets->pin(RuleSetKind::Hospitals))->toThrow(NoActiveRuleSet::class);
});

// The cache hit itself: RuleSetCacheCommittedTest (plan-WP-09 decision 5b). This case holds that pin follows each publish.
it('serves the active version through a serializing cache and drops it on publish', function (): void {
    $first = ($this->publishNew)(RuleSetKind::CriticalValues);
    expect($this->ruleSets->pin(RuleSetKind::CriticalValues))->toBe($first->id);

    $second = ($this->publishNew)(RuleSetKind::CriticalValues);
    expect($this->ruleSets->pin(RuleSetKind::CriticalValues))->toBe($second->id)
        ->and(app()->build(RuleSetService::class)->pin(RuleSetKind::CriticalValues))->toBe($second->id);
});

it('does not cache a publish that rolls back', function (): void {
    $first = ($this->publishNew)(RuleSetKind::DangerSigns);
    $draft = $this->ruleSets->createDraft(RuleSetKind::DangerSigns, 'v2', 'note');
    RuleSetFixtures::entry(RuleSetKind::DangerSigns, $draft->id);
    $this->ruleSets->submit($draft);

    try {
        DB::transaction(function () use ($draft): void {
            $this->ruleSets->publish($draft);
            expect($this->ruleSets->pin(RuleSetKind::DangerSigns))->toBe($draft->id);

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect($this->ruleSets->pin(RuleSetKind::DangerSigns))->toBe($first->id)
        ->and(app()->build(RuleSetService::class)->pin(RuleSetKind::DangerSigns))->toBe($first->id);
});

it('outside sample mode refuses an author publishing their own version, and records a second person', function (): void {
    switchSampleModeOff();
    // Decision 15: outside sample mode both people are named medical leads (NamedCliniciansTest holds the refusals).
    RuleDataFixtures::nameMedicalLeads([$this->author->id, $this->reviewer->id]);

    $draft = $this->ruleSets->createDraft(RuleSetKind::MedicineRules, 'Real list', 'Reviewed by the medical lead');
    RuleSetFixtures::entry(RuleSetKind::MedicineRules, $draft->id, ruleSetServiceEntry(RuleSetKind::MedicineRules));
    $this->ruleSets->submit($draft);

    expect(fn () => $this->ruleSets->publish($draft))->toThrow(RuleSetRefused::class, 'someone other than its author');

    $this->actingAs($this->reviewer);
    $published = $this->ruleSets->publish($draft);

    expect($published->sample_mode)->toBeFalse()
        ->and($published->reviewed_by)->toBe($this->reviewer->id)
        ->and($published->published_by)->toBe($this->reviewer->id)
        ->and($this->ruleSets->active(RuleSetKind::MedicineRules)->sampleMode)->toBeFalse();
});

it('refuses switching sample mode off while an active rule set is a sample version (check 11, RT-14)', function (): void {
    ($this->publishNew)(RuleSetKind::DangerSigns);
    ($this->publishNew)(RuleSetKind::Hospitals);

    expect(fn () => switchSampleModeOff())
        ->toThrow(InvalidSettingValue::class, 'system.sample_mode cannot be switched off while these active rule sets are sample versions: danger_signs, hospitals')
        ->and(app(SettingsService::class)->bool('system.sample_mode'))->toBeTrue();
});

it('allows switching sample mode off once every active version was published by a second person', function (): void {
    switchSampleModeOff();
    RuleDataFixtures::nameMedicalLeads([$this->author->id, $this->reviewer->id]);
    ($this->publishNew)(RuleSetKind::DangerSigns, $this->reviewer);

    expect(app(SettingsService::class)->bool('system.sample_mode'))->toBeFalse()
        ->and($this->ruleSets->active(RuleSetKind::DangerSigns)->sampleMode)->toBeFalse();
});

it('refuses steps out of order', function (): void {
    $draft = $this->ruleSets->createDraft(RuleSetKind::Hospitals, 'List', 'note');

    expect(fn () => $this->ruleSets->publish($draft))->toThrow(RuleSetRefused::class, 'is draft, not in_review')
        ->and(fn () => $this->ruleSets->sendBack($draft, 'why'))->toThrow(RuleSetRefused::class, 'is draft, not in_review');

    $this->ruleSets->submit($draft);
    expect(fn () => $this->ruleSets->submit($draft))->toThrow(RuleSetRefused::class, 'is in_review, not draft')
        ->and(fn () => $this->ruleSets->sendBack($draft, ' '))->toThrow(RuleSetRefused::class, 'needs a reason');

    $back = $this->ruleSets->sendBack($draft, 'Two hospitals missing');
    expect($back->status)->toBe(RuleSetStatus::Draft)
        ->and(DB::table('audit_logs')->where('action', 'rule_set.sent_back')->value('reason'))->toBe('Two hospitals missing');

    $other = ($this->publishNew)(RuleSetKind::Helplines);
    expect(fn () => $this->ruleSets->createDraft(RuleSetKind::Hospitals, 'x', 'y', copyOf: $other))
        ->toThrow(RuleSetRefused::class, 'cannot copy');
});

it('numbers versions per kind', function (): void {
    $a = $this->ruleSets->createDraft(RuleSetKind::MedicineRules, 'a', 'n');
    $b = $this->ruleSets->createDraft(RuleSetKind::MedicineRules, 'b', 'n');
    $c = $this->ruleSets->createDraft(RuleSetKind::DangerSigns, 'c', 'n');

    expect([$a->version_no, $b->version_no, $c->version_no])->toBe([1, 2, 1]);
});

it('needs a signed-in user', function (): void {
    auth()->logout();

    expect(fn () => $this->ruleSets->createDraft(RuleSetKind::MedicineRules, 'a', 'n'))->toThrow(LogicException::class, 'signed-in user');
});

describe('the database', function (): void {
    beforeEach(function (): void {
        // A set goes in only as a draft (plan-WP-09 decision 17): $columns that hold a status other than draft are
        // written by an UPDATE after the draft got its one entry, the way a publish writes them.
        $this->insertSet = function (array $columns): string {
            $published = array_intersect_key($columns, array_flip(['status', 'reviewed_by', 'published_by', 'published_at']));
            $id = (string) DB::table('rule_sets')->insertGetId([
                'kind' => 'medicine_rules', 'version_no' => 1, 'status' => 'draft', 'title' => 't', 'change_note' => 'n',
                'created_by' => $this->author->id, 'sample_mode' => false, ...array_diff_key($columns, $published),
            ]);
            if (($published['status'] ?? 'draft') !== 'draft') {
                RuleSetFixtures::entry(RuleSetKind::from($columns['kind'] ?? 'medicine_rules'), $id);
                DB::table('rule_sets')->where('id', $id)->update($published);
            }

            return $id;
        };
        // Each refused statement runs in its own savepoint, so the test's transaction stays usable.
        $this->refused = fn (Closure $statement) => expect(fn () => DB::transaction($statement))->toThrow(QueryException::class);
    });

    it('refuses an active non-sample version published by its author or with no reviewer (RT-14 check)', function (): void {
        $now = '2027-01-15 06:00:00+00';
        $author = $this->author->id;

        ($this->refused)(fn () => ($this->insertSet)(['status' => 'active', 'reviewed_by' => $author, 'published_by' => $author, 'published_at' => $now]));
        ($this->refused)(fn () => ($this->insertSet)(['status' => 'active', 'reviewed_by' => null, 'published_by' => $this->reviewer->id, 'published_at' => $now]));
        // Spelled out in the check: a missing publisher must not slip through as NULL.
        ($this->refused)(fn () => ($this->insertSet)(['status' => 'active', 'reviewed_by' => $this->reviewer->id, 'published_by' => null, 'published_at' => $now]));

        expect(($this->insertSet)(['status' => 'active', 'reviewed_by' => $this->reviewer->id, 'published_by' => $this->reviewer->id, 'published_at' => $now]))->toBeString()
            ->and(($this->insertSet)(['kind' => 'helplines', 'status' => 'active', 'sample_mode' => true, 'published_by' => $author, 'published_at' => $now]))->toBeString();
    });

    it('keeps one active version per kind', function (): void {
        $now = '2027-01-15 06:00:00+00';
        ($this->insertSet)(['status' => 'active', 'sample_mode' => true, 'published_by' => $this->author->id, 'published_at' => $now]);

        ($this->refused)(fn () => ($this->insertSet)(['version_no' => 2, 'status' => 'active', 'sample_mode' => true, 'published_by' => $this->author->id, 'published_at' => $now]));
        ($this->refused)(fn () => ($this->insertSet)(['version_no' => 1]));
        ($this->refused)(fn () => ($this->insertSet)(['version_no' => 2, 'kind' => 'vitamins']));
    });

    it('freezes published versions and never deletes them', function (): void {
        $active = ($this->publishNew)(RuleSetKind::MedicineRules);
        $draft = $this->ruleSets->createDraft(RuleSetKind::MedicineRules, 'v2', 'n');
        RuleSetFixtures::entry(RuleSetKind::MedicineRules, $draft->id, ruleSetServiceEntry(RuleSetKind::MedicineRules));

        ($this->refused)(fn () => DB::table('rule_sets')->where('id', $active->id)->update(['title' => 'rewritten']));
        ($this->refused)(fn () => DB::table('rule_sets')->where('id', $active->id)->update(['status' => 'draft']));
        ($this->refused)(fn () => DB::table('rule_sets')->where('id', $active->id)->delete());

        $this->ruleSets->submit($draft);
        $this->ruleSets->publish($draft);
        ($this->refused)(fn () => DB::table('rule_sets')->where('id', $active->id)->update(['status' => 'active']));

        $spare = $this->ruleSets->createDraft(RuleSetKind::MedicineRules, 'spare', 'n');
        expect(DB::table('rule_sets')->where('id', $spare->id)->delete())->toBe(1)
            ->and(RuleSet::query()->findOrFail($active->id)->status)->toBe(RuleSetStatus::Retired);
    });
});
