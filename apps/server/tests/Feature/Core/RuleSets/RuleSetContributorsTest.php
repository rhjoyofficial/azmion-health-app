<?php

declare(strict_types=1);

use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetRefused;
use App\Core\RuleSets\RuleSetService;
use App\Core\RuleSets\RuleSetStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\RuleDataFixtures;
use Tests\Support\RuleSetFixtures;

/*
 * The two-person rule covers everyone who wrote the version, not only its author (plan-WP-09 decision 15, RT-14;
 * security review HIGH of 19 Dec, DEPARTURE C-16). Outside sample mode a version is published only by someone who did
 * not write it: the creator, and every user who added, changed, removed, reordered or loaded its entries or submitted
 * it, is recorded in rule_set_contributors in the same transaction as the change (never read back from the audit
 * log), and publish refuses any of them. A reviewer who only sent the version back wrote nothing and may publish. The
 * database refuses the same publish (rule_sets_contributor_guard), so a raw UPDATE cannot skip the rule, and the list
 * of contributors only grows. In sample mode one person may still write and publish.
 */

beforeEach(function (): void {
    RuleDataFixtures::boot();
    $this->rules = app(RuleSetService::class);
    $this->author = RuleDataFixtures::staff(['ML']);
    $this->editor = RuleDataFixtures::staff(['ML']);
    $this->reviewer = RuleDataFixtures::staff(['ML']);

    $this->as = function (User $user): RuleSetService {
        RuleDataFixtures::signIn($user, stepUp: true);

        return $this->rules;
    };
    // A helplines draft by $author with the national 999 row and a second number.
    $this->draft = function (): RuleSet {
        $rules = ($this->as)($this->author);
        $draft = $rules->createDraft(RuleSetKind::Helplines, 'Helplines', 'Checked numbers');
        $rules->writeEntry($draft, null, RuleDataFixtures::validEntry(RuleSetKind::Helplines));
        $rules->writeEntry($draft, null, RuleDataFixtures::validEntry(RuleSetKind::Helplines, ['name_en' => 'Health helpline', 'number' => '16263']));

        return $draft;
    };
    $this->entryIds = fn (RuleSet $set): array => DB::table('helplines')->where('rule_set_id', $set->id)->orderBy('sort')->pluck('id')->all();
    $this->contributors = fn (RuleSet $set): array => DB::table('rule_set_contributors')->where('rule_set_id', $set->id)
        ->orderBy('first_at')->orderBy('user_id')->pluck('first_action', 'user_id')->all();
});

describe('outside sample mode', function (): void {
    beforeEach(function (): void {
        RuleDataFixtures::sampleModeOff();
        RuleDataFixtures::nameMedicalLeads([$this->author->id, $this->editor->id, $this->reviewer->id]);
    });

    it('refuses a publish by a user who wrote an entry and submitted, and lets a third named lead publish', function (): void {
        $draft = ($this->draft)();
        $editor = ($this->as)($this->editor);
        $editor->writeEntry($draft, null, RuleDataFixtures::validEntry(RuleSetKind::Helplines, ['name_en' => 'Women and children', 'number' => '109']));
        $editor->submit($draft);

        expect(fn () => ($this->as)($this->editor)->publish($draft))->toThrow(RuleSetRefused::class, 'did not write it')
            ->and($draft->refresh()->status)->toBe(RuleSetStatus::InReview);

        $published = ($this->as)($this->reviewer)->publish($draft);

        expect($published->status)->toBe(RuleSetStatus::Active)
            ->and($published->published_by)->toBe($this->reviewer->id);
    });

    it('refuses a publish by a user whose only part was one of the writes', function (string $part): void {
        $draft = ($this->draft)();
        [$first, $second] = ($this->entryIds)($draft);
        $editor = ($this->as)($this->editor);
        match ($part) {
            'changed an entry' => $editor->writeEntry($draft, $second, RuleDataFixtures::validEntry(RuleSetKind::Helplines, ['name_en' => 'Health line', 'number' => '16263'])),
            'removed an entry' => $editor->deleteEntry($draft, $second),
            'reordered the entries' => $editor->reorderEntries($draft, [$second, $first]),
            'loaded a file' => $editor->import($draft, "name_en,name_bn,number,scope,area_code,available\nNational emergency,জাতীয় জরুরি সেবা,999,national,,24/7\n"),
        };
        ($this->as)($this->author)->submit($draft);

        expect(fn () => ($this->as)($this->editor)->publish($draft))->toThrow(RuleSetRefused::class, 'did not write it')
            ->and($draft->refresh()->status)->toBe(RuleSetStatus::InReview)
            ->and(($this->as)($this->reviewer)->publish($draft)->status)->toBe(RuleSetStatus::Active);
    })->with(['changed an entry', 'removed an entry', 'reordered the entries', 'loaded a file']);

    it('refuses a publish by the user who only submitted the version', function (): void {
        $draft = ($this->draft)();
        ($this->as)($this->editor)->submit($draft, 'Numbers checked again');

        expect(fn () => ($this->as)($this->editor)->publish($draft))->toThrow(RuleSetRefused::class, 'did not write it')
            ->and($draft->refresh()->status)->toBe(RuleSetStatus::InReview);
    });

    it('still refuses the author with the words of the author rule', function (): void {
        $draft = ($this->draft)();
        ($this->as)($this->author)->submit($draft);

        expect(fn () => ($this->as)($this->author)->publish($draft))->toThrow(RuleSetRefused::class, 'someone other than its author');
    });

    it('lets a reviewer who only sent the version back publish it later', function (): void {
        $draft = ($this->draft)();
        ($this->as)($this->author)->submit($draft);
        ($this->as)($this->reviewer)->sendBack($draft, 'Add the hours of the second line');
        ($this->as)($this->author)->submit($draft, 'Hours added');

        expect(($this->as)($this->reviewer)->publish($draft)->status)->toBe(RuleSetStatus::Active);
    });

    it('keeps the named lead rule for a publisher who wrote nothing', function (): void {
        RuleDataFixtures::nameMedicalLeads([$this->author->id, $this->editor->id]);
        $draft = ($this->draft)();
        ($this->as)($this->author)->submit($draft);

        expect(fn () => ($this->as)($this->reviewer)->publish($draft))->toThrow(RuleSetRefused::class, 'named medical lead')
            ->and($draft->refresh()->status)->toBe(RuleSetStatus::InReview);
    });
});

it('lets one person write, submit and publish in sample mode, as before', function (): void {
    $draft = ($this->draft)();
    $editor = ($this->as)($this->editor);
    $editor->writeEntry($draft, null, RuleDataFixtures::validEntry(RuleSetKind::Helplines, ['name_en' => 'Women and children', 'number' => '109']));
    $editor->submit($draft);

    $published = $editor->publish($draft);

    expect($published->status)->toBe(RuleSetStatus::Active)
        ->and($published->sample_mode)->toBeTrue();
});

it('records each contributor once with the first thing they did, in the same transaction as the change', function (): void {
    $draft = ($this->draft)();
    $editor = ($this->as)($this->editor);
    [$first, $second] = ($this->entryIds)($draft);
    $editor->reorderEntries($draft, [$second, $first]);
    $editor->deleteEntry($draft, $first);

    // A refused write records nothing.
    expect(fn () => ($this->as)($this->reviewer)->writeEntry($draft, null, RuleDataFixtures::validEntry(RuleSetKind::Helplines, ['number' => 'call us'])))
        ->toThrow(ValidationException::class);

    ($this->as)($this->reviewer)->submit($draft);

    expect(($this->contributors)($draft))->toEqual([
        $this->author->id => 'created',
        $this->editor->id => 'entries_reordered',
        $this->reviewer->id => 'submitted',
    ]);
});

it('records the console system path too (sample:seed)', function (): void {
    $sampleAdmin = User::factory()->kind('staff')->create();
    $this->actingAs($sampleAdmin);

    $draft = $this->rules->asSystem()->createDraft(RuleSetKind::Helplines, 'Sample list', 'Sample data');

    expect(($this->contributors)($draft))->toBe([$sampleAdmin->id => 'created']);
});

describe('the database', function (): void {
    beforeEach(function (): void {
        $this->setId = RuleSetFixtures::draft(RuleSetKind::Helplines, $this->author->id);
        RuleSetFixtures::entry(RuleSetKind::Helplines, $this->setId);
        DB::table('rule_set_contributors')->insert([
            ['rule_set_id' => $this->setId, 'user_id' => $this->author->id, 'first_action' => 'created'],
            ['rule_set_id' => $this->setId, 'user_id' => $this->editor->id, 'first_action' => 'entry_added'],
        ]);
        DB::table('rule_sets')->where('id', $this->setId)->update(['status' => 'in_review']);
        $this->publishBy = fn (string $userId): int => DB::table('rule_sets')->where('id', $this->setId)->update([
            'status' => 'active', 'reviewed_by' => $userId, 'published_by' => $userId, 'published_at' => '2027-01-15 06:00:00+00', 'sample_mode' => false,
        ]);
    });

    it('refuses a raw publish by a contributor outside sample mode (rule_sets_contributor_guard)', function (): void {
        schemaRefuses(fn () => ($this->publishBy)($this->editor->id), 'rule_sets_contributor_guard');
        schemaAccepts(fn () => ($this->publishBy)($this->reviewer->id));
    });

    it('lets a contributor publish in sample mode', function (): void {
        schemaAccepts(fn () => DB::table('rule_sets')->where('id', $this->setId)->update([
            'status' => 'active', 'reviewed_by' => $this->editor->id, 'published_by' => $this->editor->id, 'published_at' => '2027-01-15 06:00:00+00', 'sample_mode' => true,
        ]));
    });

    it('keeps one row per version and user, with a known first action, and the list only grows', function (): void {
        $row = fn (): array => ['rule_set_id' => $this->setId, 'user_id' => $this->reviewer->id, 'first_action' => 'submitted'];

        schemaRefuses(fn () => DB::table('rule_set_contributors')->insert([...$row(), 'user_id' => $this->editor->id]), 'rule_set_contributors_rule_set_id_user_id_unique');
        schemaRefuses(fn () => DB::table('rule_set_contributors')->insert([...$row(), 'first_action' => 'reviewed']), 'rule_set_contributors_first_action_check');
        schemaRefuses(fn () => DB::table('rule_set_contributors')->where('user_id', $this->editor->id)->update(['first_action' => 'created']), 'rule_set_contributors_append_only');
        schemaRefuses(fn () => DB::table('rule_set_contributors')->where('user_id', $this->editor->id)->delete(), 'rule_set_contributors_append_only');
        schemaAccepts(fn () => DB::table('rule_set_contributors')->insert($row()));
    });

    it('goes with its draft when the draft is deleted', function (): void {
        $draftId = RuleSetFixtures::draft(RuleSetKind::DangerSigns, $this->author->id);
        DB::table('rule_set_contributors')->insert(['rule_set_id' => $draftId, 'user_id' => $this->author->id, 'first_action' => 'created']);

        schemaAccepts(fn () => DB::table('rule_sets')->where('id', $draftId)->delete());
        expect(DB::table('rule_set_contributors')->where('rule_set_id', $draftId)->count())->toBe(0);
    });

    it('takes the migration down and up again', function (): void {
        $migration = require database_path('migrations/2026_12_16_009060_create_rule_set_contributors_table.php');

        $migration->down();
        expect(DB::scalar("SELECT to_regclass('public.rule_set_contributors')"))->toBeNull()
            ->and(DB::scalar("SELECT count(*) FROM pg_trigger WHERE tgname = 'rule_sets_contributor_guard'"))->toBe(0);

        $migration->up();
        expect(DB::scalar("SELECT to_regclass('public.rule_set_contributors')"))->not->toBeNull()
            ->and(DB::scalar("SELECT count(*) FROM pg_trigger WHERE tgname = 'rule_sets_contributor_guard'"))->toBe(1);
    });
});
