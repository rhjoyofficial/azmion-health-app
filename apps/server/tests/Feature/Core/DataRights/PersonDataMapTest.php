<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ErasureStrategy;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataMap;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\PersonDataSection;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
    'message_logs.user_id', 'message_logs.person_id', 'message_logs.once_key',
];

/** M01 Foundation, M02 Accounts and the Core logs the erasure of decision 33 handles: their rows are WP-08's. */
const PDM_WP08_TABLES = [
    'persons', 'person_identities', 'person_allergies', 'person_conditions', 'privacy_rules', 'family_groups',
    'family_members', 'account_invitations', 'caregiver_links', 'access_grants', 'consent_records', 'data_rights_requests',
    'export_jobs', 'legal_holds', 'users', 'user_roles', 'user_two_factor', 'device_sessions', 'auth_events', 'auth_tickets',
    'otp_codes', 'phone_change_requests', 'phone_change_evidence', 'idempotency_keys', 'sessions', 'personal_access_tokens',
    'notifications', 'message_logs', 'access_logs', 'audit_logs', 'deletion_logs',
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

it('gives every row exactly the five fields, each in its shape, and `later` to one that is not built', function (): void {
    $settings = array_column(require database_path('data/settings-catalogue.php'), 'key');
    $problems = [];
    foreach (app(PersonDataMap::class)->rows() as $column => $row) {
        $fields = array_keys($row);
        sort($fields);
        if ($fields !== ($row['implemented'] ? ['erase', 'export', 'implemented', 'owner_wp', 'subject'] : ['erase', 'export', 'implemented', 'later', 'owner_wp', 'subject'])) {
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

it('knows for words without a person beside them which columns find the person, and the keys of the database lead there', function (): void {
    $map = app(PersonDataMap::class);
    $rows = $map->rows();
    // The words of the later packages, in a table where no column of the map names a person in every row: a new one needs its line too.
    $sure = array_column(DB::select("SELECT c.relname || '.' || a.attname AS col FROM pg_constraint k JOIN pg_class c ON c.oid = k.conrelid JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = k.conkey[1]
        WHERE k.contype = 'f' AND cardinality(k.conkey) = 1 AND a.attnotnull AND k.confrelid IN ('persons'::regclass, 'users'::regclass) AND k.connamespace = current_schema()::regnamespace"), 'col');
    $sureTables = array_map(fn (string $column): string => explode('.', $column, 2)[0], array_filter($sure, fn (string $column): bool => ($rows[$column]['subject'] ?? null) === 'person'));
    $words = array_filter(array_keys($rows), function (string $column) use ($rows, $sureTables): bool {
        [$table, $name] = explode('.', $column, 2);

        return $rows[$column]['subject'] === 'person' && $rows[$column]['owner_wp'] !== 'WP-08' && $rows[$column]['erase'] === "anonymise:{$name}" && ! in_array($table, $sureTables, true);
    });
    $told = array_filter(array_keys($rows), fn (string $column): bool => $map->foundThrough($column) !== []);
    expect($told)->toEqualCanonicalizing($words)->toContain('payments.hold_note', 'refunds.rule_snapshot', 'money_differences.note', 'money_approvals.reason');

    $keys = [];
    foreach (DB::select("SELECT k.conrelid::regclass::text AS of, k.confrelid::regclass::text AS to FROM pg_constraint k WHERE k.contype = 'f' AND k.connamespace = current_schema()::regnamespace") as $key) {
        $keys[(string) data_get($key, 'of')][] = (string) data_get($key, 'to');
    }
    $problems = [];
    foreach ($told as $column) {
        // One key or two: a difference hangs on its payment, the payment on its basket.
        $near = [$from = explode('.', $column, 2)[0], ...($keys[$from] ?? [])];
        $far = array_merge($near, ...array_map(fn (string $table): array => $keys[$table] ?? [], $near));
        foreach ($map->foundThrough($column) as $person) {
            if (($rows[$person]['subject'] ?? null) !== 'person' || ! in_array(explode('.', $person, 2)[0], $far, true)) {
                $problems[] = "{$column} through {$person}";
            }
        }
    }
    expect($problems)->toBe([]);
});

it('calls typed by hand only words of a public page in a table that names nobody, so the row says of no person that it is theirs', function (): void {
    $map = app(PersonDataMap::class);
    $typed = PersonDataMap::TYPED_BY_HAND;
    $tables = array_values(array_unique(array_map(fn (string $column): string => explode('.', $column, 2)[0], $typed)));
    $keys = array_column(DB::select("SELECT k.conrelid::regclass::text || '.' || a.attname AS col FROM pg_constraint k JOIN pg_attribute a ON a.attrelid = k.conrelid AND a.attnum = ANY (k.conkey)
        WHERE k.contype = 'f' AND k.confrelid IN ('persons'::regclass, 'users'::regclass) AND k.conrelid::regclass::text = ANY (?::text[])", ['{'.implode(',', $tables).'}']), 'col');

    expect($tables)->toBe(['contact_messages'])
        ->and(array_values(array_filter(array_keys($map->rows()), fn (string $column): bool => str_starts_with($column, 'contact_messages.'))))->toEqualCanonicalizing($typed)
        // The keys there are only say who of ours worked on it.
        ->and(array_values(array_diff($keys, $map->actorReferences())))->toBe([])
        ->and(DB::scalar("SELECT count(*) FROM information_schema.columns WHERE table_schema = 'public' AND udt_name = 'uuid' AND table_name || '.' || column_name = ANY (?::text[])", ['{'.implode(',', $typed).'}']))->toBe(0);
    foreach ($typed as $column) {
        expect($map->row($column)['export'] ?? '')->toStartWith('none: typed by hand on a public page');
    }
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

/** The real map with these columns not handled yet and everything else handled. */
function pdmMapWithout(string ...$columns): PersonDataMap
{
    $data = require database_path('data/person-data-map.php');
    foreach ($data['rows'] as $column => $row) {
        $data['rows'][$column]['implemented'] = ! in_array($column, $columns, true);
    }
    $path = (string) tempnam(sys_get_temp_dir(), 'pdm-');
    file_put_contents($path, '<?php return '.var_export($data, true).';');
    $map = new PersonDataMap($path);
    $map->rows();
    unlink($path);

    return $map;
}

it('names the tables that hold data of a person and that nobody can erase yet (decision 33: a module without an eraser stops the deletion)', function (): void {
    $person = Person::factory()->create();
    $login = (string) $person->user_id;
    $other = Person::factory()->create();
    PersonAllergy::factory()->create(['person_id' => $person->id]);
    DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $login, 'payload' => 'x', 'last_activity' => 1]);

    // By the person, by the login, and only where there is a row of this one.
    expect(pdmMapWithout()->unhandledFor($person->id, $login))->toBe([])
        ->and(pdmMapWithout('person_allergies.person_id')->unhandledFor($person->id, $login))->toBe(['person_allergies'])
        ->and(pdmMapWithout('person_allergies.person_id')->unhandledFor($other->id, (string) $other->user_id))->toBe([])
        ->and(pdmMapWithout('person_conditions.person_id', 'sessions.user_id', 'persons.id')->unhandledFor($person->id, $login))->toBe(['persons', 'sessions'])
        ->and(pdmMapWithout('users.id', 'persons.user_id')->unhandledFor($person->id, $login))->toBe(['persons', 'users'])
        ->and(pdmMapWithout('users.id', 'sessions.user_id')->unhandledFor($person->id, null))->toBe([]);
});

it('counts a column nobody can look up by an id as data, so the deletion waits (fail closed)', function (): void {
    $person = Person::factory()->create();

    expect(pdmMapWithout('otp_codes.phone_hash')->unhandledFor($person->id, (string) $person->user_id))->toBe(['otp_codes'])
        ->and(pdmMapWithout('family_groups.name')->unhandledFor($person->id, null))->toBe(['family_groups']);
});

it('leaves out the rows of logins that have no person', function (): void {
    $person = Person::factory()->create();
    $userRows = array_keys(array_filter((new PersonDataMap)->rows(), fn (array $row): bool => $row['subject'] === 'user'));

    expect($userRows)->not->toBe([])
        ->and(pdmMapWithout(...$userRows)->unhandledFor($person->id, (string) $person->user_id))->toBe([]);
});

it('answers for the real map without an error, one answer for each table', function (): void {
    $person = Person::factory()->create();
    $tables = (new PersonDataMap)->unhandledFor($person->id, (string) $person->user_id);

    expect($tables)->toBe(array_values(array_unique($tables)))
        ->and(array_diff($tables, array_map(fn (string $column): string => explode('.', $column)[0], array_keys((new PersonDataMap)->rows()))))->toBe([]);
});
