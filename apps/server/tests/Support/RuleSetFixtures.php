<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Ids\SystemActor;
use App\Core\RuleSets\RuleSetKind;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The ONE test helper that builds rule sets (plan-WP-09 decisions 16 and 17). Since WP-09 the database refuses a
 * rule set that is inserted as anything but a draft (`rule_sets_insert_guard`), the publish of an empty version or
 * of helplines without the national 999 row (`rule_sets_publish_guard`), and a critical alert whose rule sits in a
 * set that is not active (`critical_alerts_rule_active_guard`). So a test or a factory that needs an active set
 * builds it the way those guards allow: a draft, its entries, then the move to active.
 *
 * Entries are written with raw `DB::table()` inserts by table name, so a Core test gets an entry without importing
 * a module class. Values are raw column values (a jsonb column takes a JSON string, an array column a PostgreSQL
 * array literal). Rows are written in sample mode by the system actor, as the factories of WP-04 and WP-05 did.
 */
final class RuleSetFixtures
{
    /** The entry table of each kind (spec/02; the tables belong to Prescriptions, Support, Vault and AI). */
    public const array ENTRY_TABLES = [
        'medicine_rules' => 'medicine_rules',
        'danger_signs' => 'danger_signs',
        'critical_values' => 'critical_value_rules',
        'helplines' => 'helplines',
        'hospitals' => 'hospitals',
        'helper_topics' => 'helper_topics',
        'medicine_explanations' => 'medicine_explanations',
    ];

    public static function entryTable(RuleSetKind $kind): string
    {
        return self::ENTRY_TABLES[$kind->value];
    }

    /** A draft of $kind (sample mode, the next free version number of the kind), written straight to `rule_sets`. */
    public static function draft(RuleSetKind $kind, ?string $createdBy = null): string
    {
        $id = (string) Str::uuid7();
        $version = (int) DB::table('rule_sets')->where('kind', $kind->value)->max('version_no') + 1;
        DB::table('rule_sets')->insert([
            'id' => $id,
            'kind' => $kind->value,
            'version_no' => $version,
            'status' => 'draft',
            'title' => 'Sample '.$kind->value.' v'.$version,
            'change_note' => 'Sample data',
            'created_by' => $createdBy ?? SystemActor::ID,
            'sample_mode' => true,
        ]);

        return $id;
    }

    /** One entry of $kind in the draft $setId: the default entry of the kind with $values over it. Returns its id. */
    public static function entry(RuleSetKind $kind, string $setId, array $values = []): string
    {
        $id = (string) Str::uuid7();
        DB::table(self::entryTable($kind))->insert(['id' => $id, 'rule_set_id' => $setId, ...self::defaultEntry($kind), ...$values]);

        return $id;
    }

    /**
     * An ACTIVE set of $kind holding $entries (each one the default entry of the kind with those values over it; one
     * default entry when none is given). A helplines set always gets the national 999 row, without which it cannot
     * be published. The active set of the kind, if any, is retired first, as a publish does.
     *
     * @param  list<array<string, mixed>>  $entries
     */
    public static function activeSet(RuleSetKind $kind, array $entries = []): string
    {
        $setId = self::draft($kind);
        foreach ($entries === [] ? [[]] : $entries as $values) {
            self::entry($kind, $setId, $values);
        }
        if ($kind === RuleSetKind::Helplines && ! DB::table('helplines')->where('rule_set_id', $setId)->where('scope', 'national')->where('number', '999')->exists()) {
            self::entry($kind, $setId);
        }
        self::activate($setId);

        return $setId;
    }

    /** The active set of $kind as it is, or a new one with the default entry when the kind has none. */
    public static function currentActiveSet(RuleSetKind $kind): string
    {
        $active = DB::table('rule_sets')->where('kind', $kind->value)->where('status', 'active')->value('id');

        return is_string($active) ? $active : self::activeSet($kind);
    }

    /** An entry of the active set of $kind (the first by id), the set made first when the kind has none. */
    public static function activeEntryId(RuleSetKind $kind): string
    {
        $setId = self::currentActiveSet($kind);

        return (string) DB::table(self::entryTable($kind))->where('rule_set_id', $setId)->orderBy('id')->value('id');
    }

    /**
     * Takes the draft $setId to active the way the guards allow: the active set of its kind retired first, then the
     * status, the reviewer, the publisher and the time in one UPDATE (the publish guard counts the entries then).
     */
    public static function activate(string $setId): void
    {
        $set = DB::table('rule_sets')->where('id', $setId)->first(['kind', 'created_by']);
        DB::table('rule_sets')->where('kind', $set->kind)->where('status', 'active')->update(['status' => 'retired']);
        DB::table('rule_sets')->where('id', $setId)->update([
            'status' => 'active',
            'reviewed_by' => $set->created_by,
            'published_by' => $set->created_by,
            'published_at' => DB::raw('now()'),
        ]);
    }

    /** @return array<string, mixed> the columns of one valid entry of $kind (without id and rule_set_id) */
    private static function defaultEntry(RuleSetKind $kind): array
    {
        $tag = Str::lower(Str::random(10));

        return match ($kind) {
            RuleSetKind::MedicineRules => [
                'match_type' => 'generic', 'generic_name' => 'fixture-'.$tag, 'list_tag' => 'O',
                'applies_when' => '{}', 'on_violation' => 'allow',
            ],
            RuleSetKind::DangerSigns => [
                'code' => 'fixture_'.$tag, 'label_bn' => 'শ্বাস নিতে কষ্ট', 'label_en' => 'Hard to breathe',
                'applies_to' => 'all', 'action' => 'emergency_first', 'sort' => 1,
                // Decision 18: a sign is published only with a trigger phrase in each language.
                'ai_trigger_phrases_bn' => '{"শ্বাস নিতে কষ্ট"}', 'ai_trigger_phrases_en' => '{"hard to breathe"}',
            ],
            RuleSetKind::CriticalValues => [
                'code' => 'potassium', 'unit' => 'mmol/L', 'low_critical' => '2.5000', 'high_critical' => '6.5000',
                'message_bn' => 'পটাশিয়াম বিপজ্জনক মাত্রায়। এখনই ডাক্তারের সাথে কথা বলুন।',
                'message_en' => 'Potassium is at a dangerous level. Talk to a doctor now.',
            ],
            RuleSetKind::Helplines => [
                'name_en' => 'National emergency service', 'name_bn' => 'জাতীয় জরুরি সেবা', 'number' => '999',
                'scope' => 'national', 'area_id' => null, 'available' => '24/7', 'sort' => 1,
            ],
            RuleSetKind::Hospitals => [
                'upazila_id' => self::upazila(), 'name_en' => 'Sample Upazila Health Complex',
                'name_bn' => 'নমুনা উপজেলা স্বাস্থ্য কমপ্লেক্স', 'kind' => 'upazila_health_complex',
                'has_emergency' => true, 'sort' => 1,
            ],
            RuleSetKind::HelperTopics => [
                'code' => 'fixture_'.$tag, 'title_bn' => 'নমুনা: জ্বর', 'title_en' => 'Sample: fever', 'body_bn' => 'নমুনা লেখা।', 'body_en' => 'Sample text.',
                'phrases_bn' => '{"জ্বর"}', 'phrases_en' => '{"fever"}', 'source' => 'Test', 'sort' => 1,
            ],
            RuleSetKind::MedicineExplanations => [
                'ingredient_id' => IngredientFactory::new()->create()->id, 'used_for_bn' => 'নমুনা: কিসের ওষুধ।', 'used_for_en' => 'Sample: what it is for.',
                'cautions_bn' => 'নমুনা: সতর্কতা।', 'cautions_en' => 'Sample: be careful.', 'source' => 'Test',
            ],
        };
    }

    /** An upazila to hang a hospital on: an existing one, or a new country, division, district and upazila. */
    public static function upazila(): string
    {
        $existing = DB::table('areas')->where('level', 'upazila')->orderBy('code')->value('id');
        if (is_string($existing)) {
            return $existing;
        }

        $parent = null;
        foreach (['country', 'division', 'district', 'upazila'] as $sort => $level) {
            $id = (string) Str::uuid7();
            DB::table('areas')->insert([
                'id' => $id, 'level' => $level, 'parent_id' => $parent,
                'code' => 'RSF-'.Str::upper(Str::random(10)), 'name_en' => 'Fixture '.$level, 'name_bn' => 'নমুনা এলাকা',
                'in_coverage' => $level === 'upazila', 'sort' => $sort + 1,
            ]);
            $parent = $id;
        }

        return (string) $parent;
    }
}
