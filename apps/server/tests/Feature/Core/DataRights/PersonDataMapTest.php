<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ErasureStrategy;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataMap;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\PersonDataSection;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-08 decision 31: every table that holds data about a person says what an export and an erasure do with it,
 * or the build fails. The map is database/data/person-data-map.php; the FK sweep reads the live schema, so a new
 * foreign key to `persons` or `users` without a row (or a place on the actor_reference list) fails here.
 */

/** The user or person columns of the Core README "No FK by design" list (app/Core/README.md, ForeignKeyCoverageTest). */
const PDM_README_NO_FK = [
    'access_logs.user_id', 'audit_logs.actor_user_id', 'audit_logs.acting_for_person_id', 'notifications.user_id',
    'notifications.person_id', 'deletion_logs.person_id', 'recording_access_logs.user_id', 'health_video_events.user_id',
    'sessions.user_id', 'personal_access_tokens.tokenable_id', 'access_grants.grantee_id', 'bookings.cancelled_by',
    'booking_status_history.changed_by', 'fraud_signals.subject_id', 'message_logs.to_hash',
];

/** M01 Foundation, M02 Accounts and the Core logs the erasure of decision 33 handles: their rows are WP-08's. */
const PDM_WP08_TABLES = [
    'persons', 'person_identities', 'person_allergies', 'person_conditions', 'privacy_rules', 'family_groups',
    'family_members', 'account_invitations', 'caregiver_links', 'access_grants', 'consent_records', 'data_rights_requests',
    'export_jobs', 'legal_holds', 'users', 'user_roles', 'user_two_factor', 'device_sessions', 'auth_events', 'auth_tickets',
    'otp_codes', 'phone_change_requests', 'idempotency_keys', 'sessions', 'personal_access_tokens', 'notifications',
    'message_logs', 'access_logs', 'audit_logs', 'deletion_logs',
];

function pdmColumnExists(string $column): bool
{
    [$table, $name] = explode('.', $column, 2);

    return DB::table('information_schema.columns')->whereRaw('table_schema = current_schema()')
        ->where('table_name', $table)->where('column_name', $name)->exists();
}

it('maps every foreign key to persons and users, or lists it as an actor reference, never both', function (): void {
    $map = app(PersonDataMap::class);

    expect($map->foreignKeys())->not->toBeEmpty()
        ->and($map->unmappedForeignKeys())->toBe([])
        ->and(array_values(array_intersect(array_keys($map->rows()), $map->actorReferences())))->toBe([]);
});

it('maps every person or user column of the README no-FK list', function (): void {
    $rows = app(PersonDataMap::class)->rows();

    expect(array_values(array_filter(PDM_README_NO_FK, fn (string $column): bool => ! isset($rows[$column]))))->toBe([]);
});

it('maps every identifying column (decision 31 point 4), the plan\'s list included', function (): void {
    $map = app(PersonDataMap::class);
    $planList = [
        'account_invitations.phone_hash', 'account_invitations.phone_last3', 'phone_change_requests.old_phone_hash',
        'phone_change_requests.new_phone_hash', 'phone_change_requests.new_phone_enc', 'otp_codes.phone_hash',
        'auth_events.phone_hash', 'family_groups.name', 'notifications.title', 'notifications.body_enc',
        'data_rights_requests.details_enc', 'data_rights_requests.outcome_enc', 'sessions.payload',
        'staff_approvals.new_phone_enc',
    ];

    expect(array_values(array_diff($planList, $map->identifyingColumns())))->toBe([])
        ->and(array_values(array_filter($map->identifyingColumns(), fn (string $column): bool => $map->row($column) === null)))->toBe([]);
});

it('names only columns that exist in the live schema', function (): void {
    $map = app(PersonDataMap::class);
    $named = [...array_keys($map->rows()), ...$map->actorReferences(), ...$map->identifyingColumns()];

    expect(array_values(array_filter($named, fn (string $column): bool => ! pdmColumnExists($column))))->toBe([]);
});

it('gives every row exactly the five fields, each in its shape', function (): void {
    $settings = array_column(require database_path('data/settings-catalogue.php'), 'key');
    $problems = [];
    foreach (app(PersonDataMap::class)->rows() as $column => $row) {
        $fields = array_keys($row);
        sort($fields);
        if ($fields !== ['erase', 'export', 'implemented', 'owner_wp', 'subject']) {
            $problems[] = "{$column}: fields";
        }
        if (! in_array($row['subject'], ['person', 'user'], true)) {
            $problems[] = "{$column}: subject";
        }
        if (preg_match('/\A([a-z_]+\.[a-z_]+|none: \S.{9,})\z/', $row['export']) !== 1) {
            $problems[] = "{$column}: export";
        }
        if (preg_match('/\AWP-\d{2}\z/', $row['owner_wp']) !== 1 || ! is_bool($row['implemented'])) {
            $problems[] = "{$column}: owner_wp or implemented";
        }
        $strategy = ErasureStrategy::parse($row['erase']);
        if ($strategy->settingKey !== null && ! in_array($strategy->settingKey, $settings, true)) {
            $problems[] = "{$column}: no setting {$strategy->settingKey}";
        }
    }

    expect($problems)->toBe([]);
});

it('hands every M01 and M02 row and the Core logs to WP-08, and writes every WP-08 row as subject person', function (): void {
    $wrong = [];
    foreach (app(PersonDataMap::class)->rows() as $column => $row) {
        $table = explode('.', $column, 2)[0];
        if (in_array($table, PDM_WP08_TABLES, true) !== ($row['owner_wp'] === 'WP-08') || ($row['owner_wp'] === 'WP-08' && $row['subject'] !== 'person')) {
            $wrong[] = $column;
        }
    }

    expect($wrong)->toBe([]);
});

it('lets every implemented row be claimed by exactly one section of its subject, and every section claim only mapped tables', function (): void {
    expect(app(PersonDataMap::class)->claimProblems(app(PersonDataRegistry::class)))->toBe([]);

    app()->tag([PdmStraySection::class], PersonDataRegistry::SECTIONS);

    expect(app(PersonDataMap::class)->claimProblems(app(PersonDataRegistry::class)))
        ->toBe(['section pdm.stray claims pdm_no_such_table, which has no map row']);
});

it('catches a planted foreign key to users that has no row (shown once, then removed)', function (): void {
    DB::statement('CREATE TABLE pdm_planted (id uuid PRIMARY KEY, owner_id uuid REFERENCES users (id))');

    expect(app(PersonDataMap::class)->unmappedForeignKeys())->toBe(['pdm_planted.owner_id']);

    DB::statement('DROP TABLE pdm_planted');

    expect(app(PersonDataMap::class)->unmappedForeignKeys())->toBe([]);
});

it('counts the rows, the implemented rows and the rows left per owner work package', function (): void {
    $summary = app(PersonDataMap::class)->summary();

    expect($summary['rows'])->toBe(count(app(PersonDataMap::class)->rows()))
        ->and($summary['implemented'] + array_sum($summary['left']))->toBe($summary['rows'])
        ->and(array_keys($summary['left']))->toBe(collect(array_keys($summary['left']))->sort()->values()->all());

    fwrite(STDERR, sprintf("\n  person-data map: %d rows, %d implemented, left per owner: %s\n", $summary['rows'], $summary['implemented'], json_encode($summary['left'])));
});

final class PdmStraySection implements PersonDataSection
{
    public function key(): string
    {
        return 'pdm.stray';
    }

    public function tables(): array
    {
        return ['pdm_no_such_table'];
    }

    public function export(string $personId, ExportBundle $bundle): void {}

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        return new ErasureReport;
    }
}
