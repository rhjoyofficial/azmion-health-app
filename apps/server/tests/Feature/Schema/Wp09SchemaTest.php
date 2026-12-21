<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use App\Core\Http\ETag;
use App\Core\Ids\SystemActor;
use App\Core\RuleSets\RuleSetKind;
use App\Models\User;
use App\Modules\Admin\Models\Area;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Vault\Models\Observation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RuleSetFixtures;

/*
 * The database rules of WP-09's six migrations (plan-WP-09 decisions 3, 5a, 6, 7, 16, 17, 29, 30, 35, 40, 41, 42a,
 * 53, 55; Proof "Schema guards" and "Row versions held by the database"). Raw SQL, each rule refused and its
 * allowed case. A value breaks exactly one rule (PostgreSQL names the CHECK that sorts first, CLAUDE.md).
 *
 * The two WP-02 functions that WP-09 replaces each let exactly one more thing through, written first:
 * core_settings_money_check() a clear or a cancel row, core_rule_sets_guard() a true no-op on an active row.
 */

const WP09_SCHEMA_MIGRATIONS = [
    '2026_12_16_009000_add_setting_clear_cancel_and_scope_guard',
    '2026_12_16_009010_add_rule_set_guards',
    '2026_12_16_009020_add_role_guards',
    '2026_12_16_009030_create_staff_profiles_table',
    '2026_12_16_009040_add_cms_schedule_and_version_freeze',
    '2026_12_16_009050_add_cms_entries_sort',
];

function wp09SchemaUser(string $kind = 'staff', bool $sample = false): string
{
    $factory = User::factory()->kind($kind);

    return (string) ($sample ? $factory->sample() : $factory)->create()->id;
}

/** A setting definition of $type for these tests only (every scope type, no step-up). */
function wp09SchemaDefinition(string $key, string $type, ?string $allowed = null): string
{
    DB::table('setting_definitions')->insert([
        'key' => $key, 'group' => 'test', 'type' => $type, 'default_value' => $type === 'file' ? 'null' : '0',
        'allowed' => $allowed, 'edit_permission' => 'settings.edit', 'takes_effect' => 'now', 'is_sensitive' => false,
        'description_en' => 'WP-09 schema test definition', 'scope_types' => '{global,speciality,doctor,area,role}',
        'needs_step_up' => false, 'step_up_class' => 'none',
    ]);

    return $key;
}

/** One setting_changes row; $values over a global set of 1 that starts now. Returns its id. */
function wp09SchemaChange(array $values): string
{
    $id = (string) Str::uuid7();
    DB::table('setting_changes')->insert([
        'id' => $id, 'key' => 'wp09.test.int', 'scope_type' => 'global', 'scope_id' => null, 'old_value' => null,
        'new_value' => '1', 'version' => 1, 'changed_by' => SystemActor::ID, 'reason' => 'schema test',
        'effective_from' => DB::raw('now()'), 'changed_at' => DB::raw('now()'), ...$values,
    ]);

    return $id;
}

/** A scheduled set (a day ahead) of $key on an area override, and the area. @return array{0: string, 1: string} */
function wp09SchemaScheduled(string $key = 'wp09.test.int', ?string $areaId = null, string $action = 'set'): array
{
    $areaId ??= (string) Area::factory()->create()->id;
    $id = wp09SchemaChange([
        'key' => $key, 'scope_type' => 'area', 'scope_id' => $areaId, 'action' => $action,
        'new_value' => $action === 'set' ? '7' : 'null', 'effective_from' => DB::raw("now() + interval '1 day'"),
    ]);

    return [$id, $areaId];
}

/** A cancel row for $changeId on $key and the area $areaId, written now. */
function wp09SchemaCancel(string $changeId, string $areaId, string $key = 'wp09.test.int', array $values = []): string
{
    return wp09SchemaChange([
        'key' => $key, 'scope_type' => 'area', 'scope_id' => $areaId, 'action' => 'cancel',
        'cancels_change_id' => $changeId, 'new_value' => 'null', 'version' => 2, ...$values,
    ]);
}

function wp09SchemaRoleId(string $code): string
{
    return (string) DB::table('roles')->where('code', $code)->value('id');
}

/** A custom staff role copied from $basedOn. Returns its id. */
function wp09SchemaCustomRole(string $basedOn = 'OPS', bool $noHealthData = false, ?string $basedOnId = null): string
{
    $id = (string) Str::uuid7();
    $code = 'X'.Str::upper(Str::random(5));
    DB::table('roles')->insert([
        'id' => $id, 'key' => 'custom_'.Str::lower($code), 'code' => $code, 'account_kind' => 'staff',
        'name_en' => 'Custom '.$code, 'name_bn' => 'কাস্টম '.$code, 'is_system' => false, 'has_login' => true,
        'no_health_data' => $noHealthData, 'based_on_role_id' => $basedOnId ?? wp09SchemaRoleId($basedOn),
    ]);

    return $id;
}

/** A permission row of this test (not in the catalogue). Returns its id. */
function wp09SchemaPermission(bool $health): string
{
    $id = (string) Str::uuid7();
    DB::table('permissions')->insert([
        'id' => $id, 'key' => 'wp09test.'.Str::lower(Str::random(8)).'.read', 'module' => 'M11',
        'description' => 'WP-09 schema test permission', 'touches_health_data' => $health,
    ]);

    return $id;
}

function wp09SchemaGrant(string $roleId, string $permissionId): void
{
    DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
}

/** A grant to ADM through the seed path (the transaction-local flag only PermissionCatalogueSeeder sets), flag off after. */
function wp09SchemaSeedAdmGrant(string $permissionId): void
{
    DB::select("SELECT set_config('dorodi.permission_seed', 'on', true)");
    wp09SchemaGrant(wp09SchemaRoleId('ADM'), $permissionId);
    DB::select("SELECT set_config('dorodi.permission_seed', 'off', true)");
}

/** A CMS entry (draft) with one version. @return array{0: string, 1: string} entry id, version id */
function wp09SchemaCmsEntry(): array
{
    $entryId = (string) Str::uuid7();
    DB::table('cms_entries')->insert([
        'id' => $entryId, 'kind' => 'page', 'slug' => 'wp09-'.Str::lower(Str::random(8)), 'locale' => 'en', 'status' => 'draft',
    ]);

    return [$entryId, wp09SchemaCmsVersion($entryId, 1)];
}

function wp09SchemaCmsVersion(string $entryId, int $version): string
{
    $id = (string) Str::uuid7();
    DB::table('cms_entry_versions')->insert([
        'id' => $id, 'entry_id' => $entryId, 'version' => $version, 'title' => 'Version '.$version,
        'blocks' => '[]', 'seo' => '{}', 'edited_by' => SystemActor::ID,
    ]);

    return $id;
}

/** The critical value rule of a set of kind critical_values that ends in $status. */
function wp09SchemaCriticalRule(string $status): string
{
    $setId = RuleSetFixtures::draft(RuleSetKind::CriticalValues);
    $ruleId = RuleSetFixtures::entry(RuleSetKind::CriticalValues, $setId);
    match ($status) {
        'draft' => null,
        'in_review' => DB::table('rule_sets')->where('id', $setId)->update(['status' => 'in_review']),
        'active' => RuleSetFixtures::activate($setId),
        'retired' => (function () use ($setId): void {
            RuleSetFixtures::activate($setId);
            RuleSetFixtures::activeSet(RuleSetKind::CriticalValues);
        })(),
    };

    return $ruleId;
}

function wp09SchemaAlert(string $ruleId): void
{
    DB::table('critical_alerts')->insert([
        'observation_id' => Observation::factory()->critical()->create()->id, 'rule_id' => $ruleId, 'raised_at' => DB::raw('now()'),
    ]);
}

/** A row of one of the three tables WP-09 guards with a row version. @return array{0: string, 1: string} id and key column */
function wp09SchemaVersionedRow(string $table): array
{
    return match ($table) {
        'roles' => [wp09SchemaCustomRole(), 'id'],
        'staff_profiles' => (function (): array {
            $userId = wp09SchemaUser();
            DB::table('staff_profiles')->insert([
                'user_id' => $userId, 'display_name' => 'Sample Operations', 'created_by' => SystemActor::ID, 'updated_by' => SystemActor::ID,
            ]);

            return [$userId, 'user_id'];
        })(),
        'cms_entries' => [wp09SchemaCmsEntry()[0], 'id'],
    };
}

/** The names of the BEFORE UPDATE row triggers of $table. @return list<string> */
function wp09SchemaBeforeUpdateTriggers(string $table): array
{
    return array_map(fn (object $row): string => (string) $row->tgname, DB::select(
        'SELECT tgname FROM pg_trigger WHERE tgrelid = ?::regclass AND NOT tgisinternal AND (tgtype & 19) = 19 ORDER BY tgname',
        [$table],
    ));
}

/** Runs the up() or down() of one WP-09 migration inside the test's transaction. */
function wp09SchemaMigration(string $name, string $direction): void
{
    $migration = require database_path("migrations/{$name}.php");
    $migration->{$direction}();
}

beforeEach(function (): void {
    wp09SchemaDefinition('wp09.test.int', 'int');
});

// ----- 009000: clear, cancel, step-up class, scope targets (decisions 3, 5a, 6, 7) -----

it('refuses a clear or a cancel that carries a value', function (): void {
    $areaId = (string) Area::factory()->create()->id;
    schemaRefuses(fn () => wp09SchemaChange(['scope_type' => 'area', 'scope_id' => $areaId, 'action' => 'clear', 'new_value' => '5']), 'setting_changes_value_action_check');

    [$scheduled, $areaId] = wp09SchemaScheduled();
    schemaRefuses(fn () => wp09SchemaCancel($scheduled, $areaId, values: ['new_value' => '5']), 'setting_changes_value_action_check');
});

it('refuses a set of JSON null unless the definition is nullable (brand.logo_file)', function (): void {
    wp09SchemaDefinition('wp09.test.file', 'file', '{"nullable": true}');

    schemaRefuses(fn () => wp09SchemaChange(['new_value' => 'null']), 'JSON null');
    schemaRefuses(fn () => DB::table('settings')->insert([
        'key' => 'wp09.test.int', 'scope_type' => 'global', 'value' => 'null', 'version' => 1, 'updated_by' => SystemActor::ID,
    ]), 'JSON null');
    schemaAccepts(fn () => wp09SchemaChange(['key' => 'wp09.test.file', 'new_value' => 'null']));
    schemaAccepts(fn () => DB::table('settings')->insert([
        'key' => 'wp09.test.file', 'scope_type' => 'global', 'value' => 'null', 'version' => 1, 'updated_by' => SystemActor::ID,
    ]));
});

it('refuses a clear on global: global has no parent', function (): void {
    schemaRefuses(fn () => wp09SchemaChange(['action' => 'clear', 'new_value' => 'null']), 'setting_changes_clear_scope_check');
});

it('takes a clear of a bp and of a money_taka override, which the WP-02 money check refused, and still refuses a bad money set', function (): void {
    wp09SchemaDefinition('wp09.test.bp', 'bp');
    wp09SchemaDefinition('wp09.test.money', 'money_taka');
    $areaId = (string) Area::factory()->create()->id;

    foreach (['wp09.test.bp', 'wp09.test.money'] as $key) {
        schemaAccepts(fn () => wp09SchemaChange(['key' => $key, 'scope_type' => 'area', 'scope_id' => $areaId, 'action' => 'clear', 'new_value' => 'null']));
        schemaRefuses(fn () => wp09SchemaChange(['key' => $key, 'scope_type' => 'area', 'scope_id' => $areaId, 'new_value' => 'null']), 'refused (whole number');
        schemaRefuses(fn () => wp09SchemaChange(['key' => $key, 'new_value' => '-1']), 'refused (whole number');
    }
    schemaRefuses(fn () => wp09SchemaChange(['key' => 'wp09.test.bp', 'new_value' => '10001']), 'refused (whole number');
    schemaRefuses(fn () => wp09SchemaChange(['key' => 'wp09.test.money', 'new_value' => '"500"']), 'refused (whole number');
    schemaAccepts(fn () => wp09SchemaChange(['key' => 'wp09.test.bp', 'new_value' => '2000']));
});

it('keeps action and cancels_change_id together, and action within set, clear, cancel', function (): void {
    [$scheduled, $areaId] = wp09SchemaScheduled();

    schemaRefuses(fn () => wp09SchemaChange(['scope_type' => 'area', 'scope_id' => $areaId, 'action' => 'cancel', 'new_value' => 'null']), 'setting_changes_cancel_pair_check');
    schemaRefuses(fn () => wp09SchemaChange(['cancels_change_id' => $scheduled]), 'setting_changes_cancel_pair_check');
    schemaRefuses(fn () => wp09SchemaChange(['action' => 'unset', 'new_value' => 'null']), 'setting_changes_action_check');
    expect(DB::table('setting_changes')->where('id', $scheduled)->value('action'))->toBe('set');
});

it('cancels only a scheduled set or clear of the same key and scope, once', function (): void {
    wp09SchemaDefinition('wp09.test.other', 'int');
    [$scheduled, $areaId] = wp09SchemaScheduled();
    $otherArea = (string) Area::factory()->create()->id;

    schemaRefuses(fn () => wp09SchemaCancel($scheduled, $areaId, 'wp09.test.other'), 'is for another key or scope');
    schemaRefuses(fn () => wp09SchemaCancel($scheduled, $otherArea), 'is for another key or scope');

    $started = wp09SchemaChange(['scope_type' => 'area', 'scope_id' => $areaId, 'new_value' => '3', 'effective_from' => DB::raw("now() - interval '1 hour'")]);
    schemaRefuses(fn () => wp09SchemaCancel($started, $areaId), 'has started');

    $cancel = wp09SchemaCancel($scheduled, $areaId, values: ['effective_from' => DB::raw("now() + interval '2 days'")]);
    schemaRefuses(fn () => wp09SchemaCancel($cancel, $areaId), 'is a cancel');
    schemaRefuses(fn () => wp09SchemaCancel($scheduled, $areaId), 'setting_changes_one_cancel_unique');

    [$scheduledClear, $clearArea] = wp09SchemaScheduled(action: 'clear');
    schemaAccepts(fn () => wp09SchemaCancel($scheduledClear, $clearArea));
});

it('holds setting_definitions.step_up_class to its list and to needs_step_up (decision 7)', function (): void {
    $row = fn (string $key, string $class, bool $stepUp): array => [
        'key' => $key, 'group' => 'test', 'type' => 'int', 'default_value' => '0', 'edit_permission' => 'settings.edit',
        'takes_effect' => 'now', 'is_sensitive' => false, 'description_en' => 'x', 'scope_types' => '{global}',
        'needs_step_up' => $stepUp, 'step_up_class' => $class,
    ];

    schemaRefuses(fn () => DB::table('setting_definitions')->insert($row('wp09.c.a', 'bogus', true)), 'setting_definitions_step_up_class_check');
    schemaRefuses(fn () => DB::table('setting_definitions')->insert($row('wp09.c.b', 'money', false)), 'setting_definitions_step_up_pair_check');
    schemaRefuses(fn () => DB::table('setting_definitions')->insert($row('wp09.c.c', 'none', true)), 'setting_definitions_step_up_pair_check');
    schemaAccepts(fn () => DB::table('setting_definitions')->insert($row('wp09.c.d', 'money', true)));
    schemaAccepts(fn () => DB::table('setting_definitions')->insert($row('wp09.c.e', 'none', false)));
});

it('takes a scope target only when it exists for its scope type, on settings and on setting_changes (decision 6)', function (): void {
    $targets = [
        'area (upazila)' => ['area', (string) Area::factory()->create()->id],
        'area (district)' => ['area', (string) Area::factory()->level('district')->create()->id],
        'area (division)' => ['area', (string) Area::factory()->level('division')->create()->id],
        'speciality' => ['speciality', (string) Speciality::factory()->create()->id],
        'doctor' => ['doctor', (string) Doctor::factory()->create()->id],
        'role' => ['role', wp09SchemaRoleId('OPS')],
    ];
    foreach ($targets as [$type, $id]) {
        schemaAccepts(fn () => wp09SchemaChange(['scope_type' => $type, 'scope_id' => $id]));
        schemaAccepts(fn () => DB::table('settings')->insert([
            'key' => 'wp09.test.int', 'scope_type' => $type, 'scope_id' => $id, 'value' => '1', 'version' => 1, 'updated_by' => SystemActor::ID,
        ]));
    }

    foreach (['area', 'speciality', 'doctor', 'role'] as $type) {
        $missing = (string) Str::uuid7();
        schemaRefuses(fn () => wp09SchemaChange(['scope_type' => $type, 'scope_id' => $missing]), 'settings_scope_target_guard');
        schemaRefuses(fn () => DB::table('settings')->insert([
            'key' => 'wp09.test.int', 'scope_type' => $type, 'scope_id' => $missing, 'value' => '1', 'version' => 1, 'updated_by' => SystemActor::ID,
        ]), 'settings_scope_target_guard');
    }

    foreach (['union', 'country'] as $level) {
        $area = (string) Area::factory()->level($level)->create()->id;
        schemaRefuses(fn () => wp09SchemaChange(['scope_type' => 'area', 'scope_id' => $area]), 'settings_scope_target_guard');
    }
});

it('refuses to delete an area or a role that a setting, a setting change or a scoped grant names (decision 6)', function (): void {
    $bySetting = (string) Area::factory()->create()->id;
    DB::table('settings')->insert(['key' => 'wp09.test.int', 'scope_type' => 'area', 'scope_id' => $bySetting, 'value' => '1', 'version' => 1, 'updated_by' => SystemActor::ID]);
    $byChange = (string) Area::factory()->create()->id;
    wp09SchemaChange(['scope_type' => 'area', 'scope_id' => $byChange]);
    $byGrant = (string) Area::factory()->create()->id;
    DB::table('user_roles')->insert(['user_id' => wp09SchemaUser(), 'role_id' => wp09SchemaRoleId('OPS'), 'scope_type' => 'area', 'scope_id' => $byGrant]);
    $unused = (string) Area::factory()->create()->id;

    schemaRefuses(fn () => DB::table('areas')->where('id', $bySetting)->delete(), 'areas_setting_scope_delete_guard');
    schemaRefuses(fn () => DB::table('areas')->where('id', $byChange)->delete(), 'areas_setting_scope_delete_guard');
    schemaRefuses(fn () => DB::table('areas')->where('id', $byGrant)->delete(), 'areas_setting_scope_delete_guard');
    schemaAccepts(fn () => DB::table('areas')->where('id', $unused)->delete());

    $roleBySetting = wp09SchemaCustomRole();
    DB::table('settings')->insert(['key' => 'wp09.test.int', 'scope_type' => 'role', 'scope_id' => $roleBySetting, 'value' => '1', 'version' => 1, 'updated_by' => SystemActor::ID]);
    $roleByChange = wp09SchemaCustomRole();
    wp09SchemaChange(['scope_type' => 'role', 'scope_id' => $roleByChange]);
    $unusedRole = wp09SchemaCustomRole();

    schemaRefuses(fn () => DB::table('roles')->where('id', $roleBySetting)->delete(), 'roles_setting_scope_delete_guard');
    schemaRefuses(fn () => DB::table('roles')->where('id', $roleByChange)->delete(), 'roles_setting_scope_delete_guard');
    schemaAccepts(fn () => DB::table('roles')->where('id', $unusedRole)->delete());
});

// ----- 009010: rule sets (decisions 16, 17) -----

it('lets a true no-op UPDATE through on an active rule set and nothing else; a retired one takes no UPDATE at all', function (): void {
    $active = RuleSetFixtures::activeSet(RuleSetKind::DangerSigns);

    schemaAccepts(fn () => DB::update('UPDATE rule_sets SET updated_at = updated_at WHERE id = ?', [$active]));
    schemaRefuses(fn () => DB::table('rule_sets')->where('id', $active)->update(['title' => 'Changed']), 'a published version is frozen');
    schemaRefuses(fn () => DB::table('rule_sets')->where('id', $active)->update(['status' => 'draft']), 'a published version is frozen');

    RuleSetFixtures::activeSet(RuleSetKind::DangerSigns);
    expect(DB::table('rule_sets')->where('id', $active)->value('status'))->toBe('retired');
    schemaRefuses(fn () => DB::update('UPDATE rule_sets SET updated_at = updated_at WHERE id = ?', [$active]), 'a published version is frozen');
});

it('inserts a rule set only as a draft (rule_sets_insert_guard)', function (string $status): void {
    schemaRefuses(fn () => DB::table('rule_sets')->insert([
        'kind' => 'danger_signs', 'version_no' => 90, 'status' => $status, 'title' => 'x', 'change_note' => 'x',
        'created_by' => SystemActor::ID, 'published_by' => SystemActor::ID, 'reviewed_by' => SystemActor::ID,
        'published_at' => DB::raw('now()'), 'sample_mode' => true,
    ]), 'rule_sets_insert_guard');
})->with(['active', 'retired', 'in_review']);

it('refuses to publish an empty version of any kind, and takes one with an entry', function (RuleSetKind $kind): void {
    $empty = RuleSetFixtures::draft($kind);
    schemaRefuses(fn () => RuleSetFixtures::activate($empty), 'rule_sets_publish_guard');

    $set = RuleSetFixtures::activeSet($kind);
    expect(DB::table('rule_sets')->where('id', $set)->value('status'))->toBe('active');
})->with(RuleSetKind::cases());

it('refuses to publish helplines without a national 999 row; a district 999 does not count', function (): void {
    $district = (string) Area::factory()->level('district')->create()->id;

    $districtOnly = RuleSetFixtures::draft(RuleSetKind::Helplines);
    RuleSetFixtures::entry(RuleSetKind::Helplines, $districtOnly, ['scope' => 'district', 'area_id' => $district]);
    schemaRefuses(fn () => RuleSetFixtures::activate($districtOnly), 'rule_sets_publish_guard');

    $nationalOther = RuleSetFixtures::draft(RuleSetKind::Helplines);
    RuleSetFixtures::entry(RuleSetKind::Helplines, $nationalOther, ['number' => '16263']);
    schemaRefuses(fn () => RuleSetFixtures::activate($nationalOther), 'rule_sets_publish_guard');

    RuleSetFixtures::entry(RuleSetKind::Helplines, $nationalOther);
    schemaAccepts(fn () => RuleSetFixtures::activate($nationalOther));
});

it('never lets a draft or an in-review version carry a review or a publish (rule_sets_unreviewed_check)', function (): void {
    schemaRefuses(fn () => DB::table('rule_sets')->insert([
        'kind' => 'danger_signs', 'version_no' => 91, 'status' => 'draft', 'title' => 'x', 'change_note' => 'x',
        'created_by' => SystemActor::ID, 'reviewed_by' => SystemActor::ID, 'sample_mode' => true,
    ]), 'rule_sets_unreviewed_check');

    $set = RuleSetFixtures::draft(RuleSetKind::DangerSigns);
    schemaRefuses(fn () => DB::table('rule_sets')->where('id', $set)->update(['status' => 'in_review', 'published_by' => SystemActor::ID]), 'rule_sets_unreviewed_check');
    schemaRefuses(fn () => DB::table('rule_sets')->where('id', $set)->update(['published_at' => DB::raw('now()')]), 'rule_sets_unreviewed_check');
    schemaAccepts(fn () => DB::table('rule_sets')->where('id', $set)->update(['status' => 'in_review']));
});

it('raises a critical alert only on a rule of the active set (critical_alerts_rule_active_guard)', function (): void {
    foreach (['draft', 'in_review', 'retired'] as $status) {
        $rule = wp09SchemaCriticalRule($status);
        schemaRefuses(fn () => wp09SchemaAlert($rule), 'critical_alerts_rule_active_guard');
    }

    $active = wp09SchemaCriticalRule('active');
    schemaAccepts(fn () => wp09SchemaAlert($active));

    $draftRule = RuleSetFixtures::entry(RuleSetKind::CriticalValues, RuleSetFixtures::draft(RuleSetKind::CriticalValues));
    schemaRefuses(fn () => DB::table('critical_alerts')->where('rule_id', $active)->update(['rule_id' => $draftRule]), 'critical_alerts_rule_active_guard');
});

// ----- 009020: roles (decisions 29, 30, 55, 53) -----

it('keeps the admin role set to the seed path: no delete, no move out or in, no insert without the flag, no truncate (decision 29)', function (): void {
    $permission = wp09SchemaPermission(false);
    $adm = wp09SchemaRoleId('ADM');
    $ops = wp09SchemaRoleId('OPS');

    schemaRefuses(fn () => wp09SchemaGrant($adm, $permission), 'role_permissions_adm_guard');
    schemaAccepts(fn () => wp09SchemaSeedAdmGrant($permission));
    schemaRefuses(fn () => DB::table('role_permissions')->where('role_id', $adm)->where('permission_id', $permission)->delete(), 'role_permissions_adm_guard');
    schemaRefuses(fn () => DB::table('role_permissions')->where('role_id', $adm)->where('permission_id', $permission)->update(['role_id' => $ops]), 'role_permissions_adm_guard');

    $other = wp09SchemaPermission(false);
    wp09SchemaGrant($ops, $other);
    schemaRefuses(fn () => DB::table('role_permissions')->where('role_id', $ops)->where('permission_id', $other)->update(['role_id' => $adm]), 'role_permissions_adm_guard');
    schemaRefuses(fn () => DB::statement('TRUNCATE role_permissions'), 'append-only table role_permissions');
    schemaAccepts(fn () => DB::table('role_permissions')->where('role_id', $ops)->where('permission_id', $other)->delete());
    expect(DB::scalar("SELECT current_setting('dorodi.permission_seed', true)"))->toBe('off');
});

it('keeps health data away from a role with no_health_data, system or custom (decision 30)', function (string $which): void {
    $noHealth = $which === 'system' ? wp09SchemaRoleId('CE') : wp09SchemaCustomRole('CE', noHealthData: true);
    expect(DB::table('roles')->where('id', $noHealth)->value('no_health_data'))->toBeTrue();

    // true to false, always
    schemaRefuses(fn () => DB::table('roles')->where('id', $noHealth)->update(['no_health_data' => false]), 'roles_no_health_data_guard');
    // a health key granted to it
    schemaRefuses(fn () => wp09SchemaGrant($noHealth, wp09SchemaPermission(true)), 'role_permissions_health_guard');
    // a key it holds flagged as health later
    $held = wp09SchemaPermission(false);
    schemaAccepts(fn () => wp09SchemaGrant($noHealth, $held));
    schemaRefuses(fn () => DB::table('permissions')->where('id', $held)->update(['touches_health_data' => true]), 'permissions_health_flag_guard');
    // false to true while a health key is held
    $plain = $which === 'system' ? wp09SchemaRoleId('HW') : wp09SchemaCustomRole('OPS');
    wp09SchemaGrant($plain, wp09SchemaPermission(true));
    schemaRefuses(fn () => DB::table('roles')->where('id', $plain)->update(['no_health_data' => true]), 'roles_no_health_data_guard');
    // false to true with no health key: allowed (set once)
    $clean = wp09SchemaCustomRole('OPS');
    schemaAccepts(fn () => DB::table('roles')->where('id', $clean)->update(['no_health_data' => true]));
})->with(['system', 'custom']);

it('ties based_on_role_id to system roles: null exactly for a system role, a system role as target, never changed (decision 55)', function (): void {
    $custom = wp09SchemaCustomRole('OPS');

    schemaRefuses(fn () => DB::table('roles')->insert([
        'key' => 'custom_nobase', 'code' => 'XNOBASE', 'account_kind' => 'staff', 'name_en' => 'x', 'name_bn' => 'x',
        'is_system' => false, 'has_login' => true, 'based_on_role_id' => null,
    ]), 'roles_based_on_role_check');
    schemaRefuses(fn () => DB::table('roles')->insert([
        'key' => 'system_based', 'code' => 'XSYS', 'account_kind' => 'staff', 'name_en' => 'x', 'name_bn' => 'x',
        'is_system' => true, 'has_login' => true, 'based_on_role_id' => wp09SchemaRoleId('OPS'),
    ]), 'roles_based_on_role_check');
    schemaRefuses(fn () => wp09SchemaCustomRole(basedOnId: $custom), 'roles_based_on_role_guard');
    schemaRefuses(fn () => DB::table('roles')->where('id', $custom)->update(['based_on_role_id' => wp09SchemaRoleId('FIN')]), 'roles_based_on_role_guard');
    expect(DB::table('roles')->where('is_system', true)->whereNotNull('based_on_role_id')->count())->toBe(0);
});

it('holds the row version of roles, staff_profiles and cms_entries in the database (decision 53)', function (string $table): void {
    [$id, $key] = wp09SchemaVersionedRow($table);
    $write = ['roles' => ['name_en' => 'Renamed'], 'staff_profiles' => ['display_name' => 'Renamed Name'], 'cms_entries' => ['slug' => 'renamed-'.Str::lower(Str::random(6))]][$table];

    expect(RowVersion::guards($table))->toBeTrue()
        ->and(wp09SchemaBeforeUpdateTriggers($table))->not->toBe([])
        ->and(collect(wp09SchemaBeforeUpdateTriggers($table))->last())->toBe(RowVersion::TRIGGER);

    $before = ETag::of($table, $id, key: $key);
    DB::update("UPDATE {$table} SET updated_at = updated_at WHERE {$key} = ?", [$id]);
    expect(ETag::of($table, $id, key: $key))->toBe($before);

    DB::table($table)->where($key, $id)->update($write);
    $afterWrite = ETag::of($table, $id, key: $key);
    expect($afterWrite)->not->toBe($before);

    // check() and touch() go through every trigger of the table (the no-op lock and the updated_at write).
    $touched = DB::transaction(function () use ($table, $id, $key, $afterWrite): string {
        ETag::check($table, $id, $afterWrite, key: $key);

        return ETag::touch($table, $id, key: $key);
    });
    expect($touched)->not->toBe($afterWrite)->and(ETag::of($table, $id, key: $key))->toBe($touched);
})->with(['roles', 'staff_profiles', 'cms_entries']);

it('says a table is guarded only while its trigger is switched on (the test the base left open)', function (): void {
    expect(RowVersion::guards('roles'))->toBeTrue();

    DB::statement('ALTER TABLE roles DISABLE TRIGGER zz_row_version');
    expect(RowVersion::guards('roles'))->toBeFalse();

    DB::statement('ALTER TABLE roles ENABLE TRIGGER zz_row_version');
    expect(RowVersion::guards('roles'))->toBeTrue();
});

// ----- 009030: staff_profiles (decision 35) -----

it('keeps staff_profiles to staff and partner accounts, and a sample account to a SAMPLE- number', function (): void {
    $profile = fn (string $userId, array $values = []): bool => DB::table('staff_profiles')->insert([
        'user_id' => $userId, 'display_name' => 'Sample Name', 'created_by' => SystemActor::ID, 'updated_by' => SystemActor::ID, ...$values,
    ]);

    schemaRefuses(fn () => $profile(wp09SchemaUser('patient')), 'staff_profiles_kind_guard');
    schemaRefuses(fn () => $profile(wp09SchemaUser('doctor')), 'staff_profiles_kind_guard');
    schemaAccepts(fn () => $profile(wp09SchemaUser('staff'), ['bmdc_number' => 'A-12345']));
    schemaAccepts(fn () => $profile(wp09SchemaUser('partner')));

    $sample = wp09SchemaUser('staff', sample: true);
    schemaRefuses(fn () => $profile($sample, ['bmdc_number' => 'A-12345']), 'staff_profiles_kind_guard');
    schemaAccepts(fn () => $profile($sample, ['bmdc_number' => 'SAMPLE-ML-0001']));
    schemaRefuses(fn () => DB::table('staff_profiles')->where('user_id', $sample)->update(['bmdc_number' => 'A-12345']), 'staff_profiles_kind_guard');
});

it('holds the shapes of a staff profile: name 2 to 80 after trim, title up to 80, BMDC number', function (): void {
    $profile = fn (array $values): bool => DB::table('staff_profiles')->insert([
        'user_id' => wp09SchemaUser(), 'display_name' => 'Sample Name', 'created_by' => SystemActor::ID, 'updated_by' => SystemActor::ID, ...$values,
    ]);

    schemaRefuses(fn () => $profile(['display_name' => ' A ']), 'staff_profiles_display_name_check');
    schemaRefuses(fn () => $profile(['display_name' => str_repeat('a', 81)]), 'staff_profiles_display_name_check');
    schemaRefuses(fn () => $profile(['display_name' => ' Padded Name']), 'staff_profiles_display_name_check');
    schemaRefuses(fn () => $profile(['title' => str_repeat('t', 81)]), 'staff_profiles_title_check');
    schemaRefuses(fn () => $profile(['bmdc_number' => 'a-123']), 'staff_profiles_bmdc_number_check');
    schemaRefuses(fn () => $profile(['bmdc_number' => 'AB']), 'staff_profiles_bmdc_number_check');
    schemaAccepts(fn () => $profile(['display_name' => 'Al', 'title' => str_repeat('t', 80), 'bmdc_number' => 'A-123456789012345678']));
});

// ----- 009040, 009050: CMS (decisions 40, 41, 42a) -----

it('schedules a CMS version only with its time and only a version of the same entry', function (): void {
    [$entry, $version] = wp09SchemaCmsEntry();
    [, $foreign] = wp09SchemaCmsEntry();

    schemaRefuses(fn () => DB::table('cms_entries')->where('id', $entry)->update(['scheduled_version_id' => $version]), 'cms_entries_schedule_pair_check');
    schemaRefuses(fn () => DB::table('cms_entries')->where('id', $entry)->update(['scheduled_for' => DB::raw("now() + interval '1 day'")]), 'cms_entries_schedule_pair_check');
    schemaRefuses(fn () => DB::table('cms_entries')->where('id', $entry)->update(['scheduled_version_id' => $foreign, 'scheduled_for' => DB::raw("now() + interval '1 day'")]), 'cms_entries_scheduled_version_foreign');
    schemaAccepts(fn () => DB::table('cms_entries')->where('id', $entry)->update(['scheduled_version_id' => $version, 'scheduled_for' => DB::raw("now() + interval '1 day'")]));
});

it('never changes a CMS version, and never deletes one an entry publishes or schedules; an entry delete takes its versions', function (): void {
    [$entry, $published] = wp09SchemaCmsEntry();
    $scheduled = wp09SchemaCmsVersion($entry, 2);
    $loose = wp09SchemaCmsVersion($entry, 3);
    DB::table('cms_entries')->where('id', $entry)->update([
        'status' => 'published', 'published_version_id' => $published, 'published_at' => DB::raw('now()'),
        'scheduled_version_id' => $scheduled, 'scheduled_for' => DB::raw("now() + interval '1 day'"),
    ]);

    schemaRefuses(fn () => DB::table('cms_entry_versions')->where('id', $loose)->update(['title' => 'Changed']), 'cms_entry_versions_frozen');
    schemaRefuses(fn () => DB::table('cms_entry_versions')->where('id', $published)->delete(), 'cms_entry_versions_delete_guard');
    schemaRefuses(fn () => DB::table('cms_entry_versions')->where('id', $scheduled)->delete(), 'cms_entry_versions_delete_guard');
    schemaAccepts(fn () => DB::table('cms_entry_versions')->where('id', $loose)->delete());

    schemaAccepts(fn () => DB::table('cms_entries')->where('id', $entry)->delete());
    expect(DB::table('cms_entry_versions')->where('entry_id', $entry)->count())->toBe(0);
});

it('keeps cms_entries.sort between 0 and 9999, 0 by default (decision 42a)', function (): void {
    [$entry] = wp09SchemaCmsEntry();
    expect(DB::table('cms_entries')->where('id', $entry)->value('sort'))->toBe(0);

    schemaRefuses(fn () => DB::table('cms_entries')->where('id', $entry)->update(['sort' => -1]), 'cms_entries_sort_check');
    schemaRefuses(fn () => DB::table('cms_entries')->where('id', $entry)->update(['sort' => 10000]), 'cms_entries_sort_check');
    schemaAccepts(fn () => DB::table('cms_entries')->where('id', $entry)->update(['sort' => 9999]));
    schemaAccepts(fn () => DB::table('cms_entries')->where('id', $entry)->update(['sort' => 0]));
});

// ----- all six: down and up again (Rollback) -----

it('takes the six migrations down and up again: the guards go and come back, areas keeps its row version, the WP-02 bodies return', function (): void {
    foreach (array_reverse(WP09_SCHEMA_MIGRATIONS) as $name) {
        wp09SchemaMigration($name, 'down');
    }

    expect(RowVersion::guards('roles'))->toBeFalse()
        ->and(RowVersion::guards('cms_entries'))->toBeFalse()
        ->and(DB::scalar("SELECT to_regclass('public.staff_profiles')"))->toBeNull()
        ->and(RowVersion::guards('areas'))->toBeTrue()
        ->and(DB::scalar("SELECT count(*) FROM information_schema.columns WHERE table_name = 'setting_changes' AND column_name IN ('action', 'cancels_change_id')"))->toBe(0)
        ->and(DB::scalar("SELECT count(*) FROM information_schema.columns WHERE table_name = 'cms_entries' AND column_name IN ('sort', 'scheduled_for')"))->toBe(0)
        ->and((string) DB::scalar("SELECT pg_get_functiondef('core_settings_money_check'::regproc)"))->not->toContain('action')
        ->and((string) DB::scalar("SELECT pg_get_functiondef('core_rule_sets_guard'::regproc)"))->not->toContain('to_jsonb(NEW) = to_jsonb(OLD)');

    foreach (WP09_SCHEMA_MIGRATIONS as $name) {
        wp09SchemaMigration($name, 'up');
    }

    expect(RowVersion::guards('roles'))->toBeTrue()
        ->and(RowVersion::guards('staff_profiles'))->toBeTrue()
        ->and(RowVersion::guards('cms_entries'))->toBeTrue()
        ->and(DB::table('roles')->where('code', 'CE')->value('no_health_data'))->toBeTrue();
});
