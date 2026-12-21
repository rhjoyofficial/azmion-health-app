<?php

declare(strict_types=1);

use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use Illuminate\Support\Facades\DB;
use Tests\Support\CommittedChild;
use Tests\Support\RuleSetFixtures;

/*
 * The rule set cache, proven with real commits (plan-WP-09 decision 5b, review R5), the same way as
 * SettingsCacheCommittedTest: a forked child with its own connection and no open transaction, the file store. The
 * child publishes a danger-signs version through RuleSetService::asSystem() (sample mode on, so one person may
 * publish), reads the active version (stored), changes the row behind the cache's back (still served from the
 * cache), then publishes a second version (changing() on commit): the new one is served at once. Written green
 * BEFORE decision 5b lands, so 5b cannot hide a broken cache.
 */

const RULE_SET_CACHE_COMMITTED_SAMPLE_MODE = 'system.sample_mode';

it('stores the active version in the file cache, serves it from there, and drops it when a publish commits', function (): void {
    $marker = CommittedChild::marker();
    $cacheDir = storage_path('framework/cache/test-rule-sets-committed-'.bin2hex(random_bytes(4)));
    $definitions = DB::table('setting_definitions')->where('key', RULE_SET_CACHE_COMMITTED_SAMPLE_MODE)->exists()
        ? [] : [RULE_SET_CACHE_COMMITTED_SAMPLE_MODE];

    try {
        $seen = CommittedChild::run($cacheDir, function (): array {
            // The publish rule reads system.sample_mode; the child sees committed rows only.
            DB::table('setting_definitions')->insertOrIgnore([
                'key' => RULE_SET_CACHE_COMMITTED_SAMPLE_MODE, 'group' => 'system', 'type' => 'bool', 'default_value' => 'true',
                'edit_permission' => 'settings.edit', 'takes_effect' => 'now', 'is_sensitive' => false,
                'description_en' => 'Sample mode (committed cache test row).', 'scope_types' => '{global}',
            ]);
            $kind = RuleSetKind::DangerSigns;
            $publish = function (string $title) use ($kind): RuleSet {
                $rules = app()->build(RuleSetService::class)->asSystem();
                $draft = $rules->createDraft($kind, $title, 'Committed cache test');
                RuleSetFixtures::entry($kind, $draft->id);
                $rules->submit($draft);

                return $rules->publish($draft);
            };

            $first = $publish('First');
            $rules = app()->build(RuleSetService::class);
            $stored = $rules->active($kind);
            CommittedChild::rawChange('UPDATE rule_sets SET version_no = 41 WHERE id = ?', [$first->id]);

            $values = [
                'first_is_active' => $stored->id === $first->id,
                'first_version' => $stored->versionNo,
                'hit_version' => $rules->active($kind)->versionNo,
                'hit_other_request_version' => app()->build(RuleSetService::class)->active($kind)->versionNo,
                'table_version' => (int) DB::table('rule_sets')->where('id', $first->id)->value('version_no'),
                'in_transaction' => DB::transactionLevel(),
            ];

            $second = $publish('Second');

            return $values + [
                'after_publish_is_second' => $rules->active($kind)->id === $second->id,
                'after_publish_other_request_is_second' => app()->build(RuleSetService::class)->active($kind)->id === $second->id,
            ];
        });

        expect($seen)->toBe([
            'first_is_active' => true,
            'first_version' => 1,
            'hit_version' => 1,
            'hit_other_request_version' => 1,
            'table_version' => 41,
            'in_transaction' => 0,
            'after_publish_is_second' => true,
            'after_publish_other_request_is_second' => true,
        ]);
    } finally {
        CommittedChild::cleanUp($marker, $cacheDir, $definitions);
    }

    expect(DB::table('rule_sets')->where('kind', 'danger_signs')->count())->toBe(0);
});
