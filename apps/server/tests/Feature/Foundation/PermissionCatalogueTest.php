<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Modules\Foundation\Support\PermissionAliases;
use App\Modules\Foundation\Support\PermissionKeys;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminGrants;

/*
 * The permission catalogue against the spec text itself (plan-WP-07 decision 32, R21).
 *
 * `tests/Schema/spec03-permissions.json` is written by `python scripts/spec-permissions.py` from spec/03 section 3
 * (never edit it by hand; `--check` in scripts/check.ps1 and CI fails when it drifts). `database/data/permission-matrix.php`
 * is the one source of the catalogue: PermissionCatalogueSeeder reads only that file (its header lists the row fields).
 */

const PERMS_ROLE_ORDER = ['PAT', 'FAD', 'DEP', 'CG', 'DOC', 'DUT', 'SUP', 'HW', 'PU', 'OPS', 'FIN', 'CE', 'ML', 'ADM', 'APR'];

/** @return array{roles: list<string>, modules: array<string, array{title: string, notes: string|null, rows: list<array{action: string, letters: array<string, string>}>}>} */
function permsYardstick(): array
{
    /** @var array{roles: list<string>, modules: array<string, array{title: string, notes: string|null, rows: list<array{action: string, letters: array<string, string>}>}>} */
    return json_decode((string) file_get_contents(base_path('tests/Schema/spec03-permissions.json')), true, flags: JSON_THROW_ON_ERROR);
}

/** @return list<array<string, mixed>> */
function permsMatrix(): array
{
    return PermissionCatalogueSeeder::matrix();
}

/** @return array<string, string> role code => letter of one matrix row */
function permsLetters(array $row): array
{
    return array_combine(PERMS_ROLE_ORDER, explode(' ', (string) $row['letters']));
}

/** @return list<string> sorted "ROLE key" pairs the matrix grants */
function permsSeedGrants(): array
{
    $pairs = [];
    foreach (permsMatrix() as $row) {
        foreach (permsLetters($row) as $role => $letter) {
            if (in_array($letter[0], ['A', 'O', 'S', 'R'], true)) {
                $pairs[] = "{$role} {$row['key']}";
            }
        }
    }
    sort($pairs);

    return $pairs;
}

/** @return list<string> sorted "ROLE key" pairs in role_permissions */
function permsDbGrants(): array
{
    return DB::table('role_permissions')
        ->join('roles', 'roles.id', '=', 'role_permissions.role_id')
        ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
        ->selectRaw("roles.code || ' ' || permissions.key AS pair")
        ->pluck('pair')
        ->sort() // PHP byte order, as permsSeedGrants() (the database collation orders '.' and '_' otherwise)
        ->values()
        ->all();
}

/** Every row of both tables, times included, so a second seed that touches anything shows. */
function permsSnapshot(): array
{
    return [
        DB::table('permissions')->orderBy('key')->get()->map(fn (object $r): array => (array) $r)->all(),
        DB::table('role_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->map(fn (object $r): array => (array) $r)->all(),
    ];
}

describe('the matrix file against spec/03 section 3', function (): void {
    it('reads all 16 module tables of spec/03 into the yardstick', function (): void {
        $yardstick = permsYardstick();

        expect($yardstick['roles'])->toBe(PERMS_ROLE_ORDER)
            ->and(array_keys($yardstick['modules']))->toBe(array_map(fn (int $n): string => sprintf('M%02d', $n), range(1, 16)))
            ->and(array_sum(array_map(fn (array $m): int => count($m['rows']), $yardstick['modules'])))->toBe(174);
    });

    it('holds every yardstick row exactly once, in its module, with the same letters', function (): void {
        $problems = [];
        $specRows = array_values(array_filter(permsMatrix(), fn (array $r): bool => $r['spec_action'] !== null));

        foreach (permsYardstick()['modules'] as $module => $table) {
            foreach ($table['rows'] as $row) {
                $found = array_values(array_filter($specRows, fn (array $r): bool => $r['module'] === $module && $r['spec_action'] === $row['action']));
                if (count($found) !== 1) {
                    $problems[] = "{$module} [{$row['action']}]: found ".count($found).' times';

                    continue;
                }
                if (permsLetters($found[0]) !== $row['letters']) {
                    $problems[] = "{$module} [{$row['action']}]: letters differ";
                }
            }
        }

        expect($problems)->toBe([])
            ->and(count($specRows))->toBe(174);
    });

    it('gives every row a unique dotted key, a module, 15 known letters, and a scope where O, S, R or * asks for one', function (): void {
        $problems = [];
        $keys = array_column(permsMatrix(), 'key');

        foreach (permsMatrix() as $row) {
            $key = (string) $row['key'];
            if (preg_match('/^[a-z_]+\.[a-z_]+(\.[a-z_]+)?$/', $key) !== 1) {
                $problems[] = "{$key}: key is not module.object.verb";
            }
            if (preg_match('/^M(0[1-9]|1[0-6])$/', (string) $row['module']) !== 1) {
                $problems[] = "{$key}: module {$row['module']}";
            }
            $letters = explode(' ', (string) $row['letters']);
            if (count($letters) !== 15 || array_filter($letters, fn (string $l): bool => preg_match('/^[AOSRN-]\*?$/', $l) !== 1) !== []) {
                $problems[] = "{$key}: letters [{$row['letters']}]";

                continue;
            }
            if (permsLetters($row)['DEP'] !== '-') {
                $problems[] = "{$key}: the dependant has no login";
            }
            if (! is_bool($row['touches_health_data'])) {
                $problems[] = "{$key}: touches_health_data is not a bool";
            }
            $asksScope = array_filter($letters, fn (string $l): bool => in_array($l[0], ['O', 'S', 'R'], true) || str_ends_with($l, '*')) !== [];
            $grants = array_filter($letters, fn (string $l): bool => in_array($l[0], ['A', 'O', 'S', 'R'], true)) !== [];
            if ($asksScope && $grants && ! (is_string($row['scope']) && $row['scope'] !== '')) {
                $problems[] = "{$key}: grants with O, S, R or * but states no scope";
            }
        }

        expect($problems)->toBe([])
            ->and($keys)->toBe(array_values(array_unique($keys)));
    });

    it('lists each extra key (not a spec row) with a description and the decision that adds it', function (): void {
        $extras = array_values(array_filter(permsMatrix(), fn (array $r): bool => $r['spec_action'] === null));

        expect(array_column($extras, 'key'))->toEqualCanonicalizing([
            'settings.edit', 'settings.edit_clinical', 'settings.edit_medical_lead', 'settings.edit_content',
            'foundation.users.unlock', 'foundation.second_step.reset', 'accounts.security.manage_own',
            // plan-WP-09 decision 34: named departures, each with its source in the matrix.
            'admin.settings.read_money', 'admin.settings.read_history', 'admin.clinical_rules.read',
            // plan-WP-08 decision 40 (Interfaces 4): AD-09 patient look-up and legal holds.
            'accounts.patient_lookup', 'foundation.legal_holds.manage',
            // plan-WP-08 decision 40 with CR-28: the accept of a deletion.
            'accounts.deletion.accept',
            // plan-WP-08 decision 28: the consent log of other people, apart from the own history.
            'accounts.consent_log.read',
            // plan-WP-12 decision 46: the office list of bookings.
            'booking.bookings.read_office',
            // plan-WP-15 decisions 18 and 19: an admin publishes a text; the message log has a key of its own.
            'support.templates.publish', 'support.message_log.read',
            // plan-WP-15 decision 42: a doctor answers our question; the complaint behind it is never shown.
            'support.complaints.answer_own',
            // plan-WP-13 decision 46: the own payout account, held payments, the payouts of one doctor.
            'payments.payout_account.change_own', 'payments.held_payments.decide', 'payments.payout_holds.lift',
            // plan-WP-17 decision 24: the supervisor closes a consult for a doctor who cannot.
            'prescriptions.consults.close_for_doctor',
            // plan-WP-13 decision 44: an admin may be the second person of finance, and only that.
            'payments.payout_items.agree_not_paid',
            // plan-WP-24, main's word of 31 Dec: to take a report out of the house as a file is a right of its own.
            'admin.reports.export',
            // plan-WP-19 decisions 9 and 10: the notes of an own consult, own templates and favourites.
            'doctor_portal.notes.write', 'doctor_portal.templates.manage_own',
            // plan-WP-25, departure of 31 Dec: to look at the deletions is not the right to let a stopped one go on.
            'foundation.retention.release',
        ]);
        foreach ($extras as $row) {
            expect($row['description'] ?? '')->not->toBe('')
                ->and($row['reason'] ?? '')->not->toBe('');
        }
    });

    it('lets nobody take a report away as a file who may not run one (plan-WP-24)', function (): void {
        $byKey = array_column(permsMatrix(), null, 'key');
        $holders = fn (string $key): array => array_keys(array_filter(permsLetters($byKey[$key]), fn (string $l): bool => in_array($l[0], ['A', 'O', 'S', 'R'], true)));

        expect($holders('admin.reports.export'))->toBe(['OPS', 'FIN', 'ML', 'ADM', 'APR'])
            ->and(array_diff($holders('admin.reports.export'), $holders('admin.reports.run')))->toBe([])
            ->and($byKey['admin.reports.export']['touches_health_data'])->toBeTrue();
    });

    it('grants the four settings edit keys as spec/03 M11 says (plan-WP-05 decision 17)', function (): void {
        $byKey = array_column(permsMatrix(), null, 'key');
        $holders = fn (string $key): array => array_keys(array_filter(permsLetters($byKey[$key]), fn (string $l): bool => in_array($l[0], ['A', 'O', 'S', 'R'], true)));

        expect($holders('settings.edit'))->toBe(['ADM'])
            ->and($holders('settings.edit_clinical'))->toBe(['ML', 'ADM'])
            ->and($holders('settings.edit_medical_lead'))->toBe(['ML'])
            ->and($holders('settings.edit_content'))->toBe(['CE', 'ADM']);
    });

    it('lets only an admin release a deletion the brake stopped (plan-WP-25, departure of 31 Dec)', function (): void {
        $row = array_column(permsMatrix(), null, 'key')['foundation.retention.release'];

        expect(array_keys(array_filter(permsLetters($row), fn (string $l): bool => $l[0] !== 'N' && $l !== '-')))->toBe(['ADM'])
            ->and($row['touches_health_data'])->toBeFalse();
    });

    it('lets an admin publish a text and never a content editor, and opens the message log to operations and admins (plan-WP-15)', function (): void {
        $byKey = array_column(permsMatrix(), null, 'key');
        $holders = fn (string $key): array => array_keys(array_filter(permsLetters($byKey[$key]), fn (string $l): bool => in_array($l[0], ['A', 'O', 'S', 'R'], true)));

        expect($holders('support.templates.edit'))->toBe(['CE', 'ADM'])
            ->and($holders('support.templates.publish'))->toBe(['ADM'])
            ->and($holders('support.message_log.read'))->toBe(['OPS', 'ADM'])
            ->and($byKey['support.message_log.read']['touches_health_data'])->toBeFalse();
    });

    it('lets doctors answer a question of ours, and marks chats and complaints as health data (plan-WP-15 decision 42)', function (): void {
        $byKey = array_column(permsMatrix(), null, 'key');

        expect(array_keys(array_filter(permsLetters($byKey['support.complaints.answer_own']), fn (string $l): bool => $l[0] === 'O')))->toBe(['DOC', 'DUT']);
        foreach (['support.complaints.file', 'support.complaints.handle', 'support.complaints.answer_own', 'support.chat.use', 'support.chat.answer'] as $key) {
            expect($byKey[$key]['touches_health_data'])->toBeTrue($key);
        }
    });

    it('grants the three WP-09 read keys as plan-WP-09 decision 34 says, none touching health data', function (): void {
        $byKey = array_column(permsMatrix(), null, 'key');
        $holders = fn (string $key): array => array_keys(array_filter(permsLetters($byKey[$key]), fn (string $l): bool => in_array($l[0], ['A', 'O', 'S', 'R'], true)));

        expect($holders('admin.settings.read_money'))->toBe(['FIN', 'ADM'])
            ->and($holders('admin.settings.read_history'))->toBe(['ADM', 'APR'])
            ->and($holders('admin.clinical_rules.read'))->toBe(['OPS', 'CE', 'ML', 'ADM'])
            ->and(array_filter(
                ['admin.settings.read_money', 'admin.settings.read_history', 'admin.clinical_rules.read'],
                fn (string $key): bool => $byKey[$key]['touches_health_data'] !== false,
            ))->toBe([]);
    });

    it('lets only an admin accept a deletion, as a permission that touches health data (CR-28, plan-WP-08 decision 40)', function (): void {
        $row = array_column(permsMatrix(), null, 'key')['accounts.deletion.accept'] ?? null;

        expect($row)->not->toBeNull()
            ->and(array_keys(array_filter(permsLetters($row), fn (string $l): bool => in_array($l[0], ['A', 'O', 'S', 'R'], true))))->toBe(['ADM'])
            ->and($row['touches_health_data'])->toBeTrue();
    });

    it('gives the consent log of other people to operations and admins only, whoever reads the own history (plan-WP-08 decision 28)', function (): void {
        $row = array_column(permsMatrix(), null, 'key')['accounts.consent_log.read'] ?? null;

        expect($row)->not->toBeNull()
            ->and(array_filter(permsLetters($row), fn (string $l): bool => in_array($l[0], ['A', 'O', 'S', 'R'], true)))->toBe(['OPS' => 'R', 'ADM' => 'A'])
            ->and($row['touches_health_data'])->toBeFalse();
    });

    it('holds every PermissionKeys constant and every settings edit permission', function (): void {
        $keys = array_column(permsMatrix(), 'key');
        /** @var list<array{who: string}> $settings */
        $settings = require database_path('data/settings-catalogue.php');

        expect(array_values(array_diff(PermissionKeys::all(), $keys)))->toBe([])
            ->and(array_values(array_diff(array_unique(array_column($settings, 'who')), $keys)))->toBe([]);
    });

    it('never grants a content editor a permission that touches health data (spec/02, RL-10)', function (): void {
        $problems = array_values(array_filter(
            permsMatrix(),
            fn (array $r): bool => $r['touches_health_data'] && in_array(permsLetters($r)['CE'][0], ['A', 'O', 'S', 'R'], true),
        ));

        expect(array_column($problems, 'key'))->toBe([]);
    });
});

describe('every key the code asks for is in the catalogue', function (): void {
    it('finds no can:, Gate::allows, ->can( or PermissionKeys:: key outside the catalogue', function (): void {
        $catalogue = array_column(permsMatrix(), 'key');
        $constants = (new ReflectionClass(PermissionKeys::class))->getConstants();
        $asked = [];

        $files = [];
        foreach ([app_path(), base_path('routes')] as $dir) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        foreach ($files as $path) {
            $source = (string) file_get_contents($path);
            // 'can:key' and "can:key" in route middleware (a policy ability with a model argument has no dot).
            preg_match_all('/[\'"]can:([a-z_.]+)/', $source, $m1);
            // Gate::allows / denies / check / authorize / inspect ('key'), ->can('key'), ->cannot('key'), ->cant('key').
            preg_match_all('/(?:Gate::(?:allows|denies|check|authorize|inspect|any|none)|->(?:can|cannot|cant|authorize))\(\s*[\'"]([a-z_.]+)[\'"]/', $source, $m2);
            // PermissionKeys::CONSTANT anywhere in the code.
            preg_match_all('/PermissionKeys::([A-Z_]+)\b/', $source, $m3);

            foreach ([...$m1[1], ...$m2[1]] as $ability) {
                if (str_contains($ability, '.')) {
                    $asked[$ability] = $path;
                }
            }
            foreach ($m3[1] as $constant) {
                if (isset($constants[$constant]) && is_string($constants[$constant])) {
                    $asked[$constants[$constant]] = $path;
                }
            }
        }

        $missing = array_diff_key($asked, array_flip($catalogue));

        expect($asked)->not->toBe([])
            ->and($missing)->toBe([]);
    });
});

describe('PermissionCatalogueSeeder', function (): void {
    beforeEach(function (): void {
        $this->seed(PermissionCatalogueSeeder::class);
    });

    it('writes every matrix key with its module, description and health flag', function (): void {
        $rows = DB::table('permissions')->orderBy('key')->get()->keyBy('key');

        expect($rows->keys()->all())->toEqualCanonicalizing(array_column(permsMatrix(), 'key'));
        foreach (permsMatrix() as $row) {
            $db = $rows[$row['key']];
            expect($db->module)->toBe($row['module'])
                ->and($db->description)->toBe($row['spec_action'] ?? $row['description'])
                ->and($db->touches_health_data)->toBe($row['touches_health_data']);
        }
    });

    it('grants exactly the A, O, S and R letters to the system roles', function (): void {
        expect(permsDbGrants())->toBe(permsSeedGrants());
    });

    it('never gives a content editor a health data permission in the database', function (): void {
        $count = DB::table('role_permissions')
            ->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('roles.code', 'CE')
            ->where('permissions.touches_health_data', true)
            ->count();

        expect($count)->toBe(0)
            ->and(DB::table('role_permissions')->join('roles', 'roles.id', '=', 'role_permissions.role_id')->where('roles.code', 'CE')->count())->toBeGreaterThan(0);
    });

    it('changes nothing when run a second time', function (): void {
        $before = permsSnapshot();

        $this->seed(PermissionCatalogueSeeder::class);

        expect(permsSnapshot())->toBe($before);
    });

    it('never undoes an admin change to an existing grant of a role other than ADM (R21)', function (): void {
        $ops = DB::table('roles')->where('code', 'OPS')->value('id');
        $areas = DB::table('permissions')->where('key', 'admin.areas.manage')->value('id');
        $roster = DB::table('permissions')->where('key', 'doctors.roster.manage')->value('id');

        // The admin takes the area screen from OPS ...
        DB::table('role_permissions')->where(['role_id' => $ops, 'permission_id' => $areas])->delete();
        // ... and gives FIN the duty roster, a grant the seed never makes (spec/03 M03: FIN N).
        $fin = DB::table('roles')->where('code', 'FIN')->value('id');
        DB::table('role_permissions')->insert(['role_id' => $fin, 'permission_id' => $roster]);

        $this->seed(PermissionCatalogueSeeder::class);

        expect(DB::table('role_permissions')->where(['role_id' => $ops, 'permission_id' => $areas])->exists())->toBeFalse()
            ->and(DB::table('role_permissions')->where(['role_id' => $fin, 'permission_id' => $roster])->exists())->toBeTrue();
    });

    it('puts back a missing ADM grant on every run and moves the version of ADM only (plan-WP-09 decisions 29, 33)', function (): void {
        $roles = DB::table('roles')->whereIn('code', ['ADM', 'OPS', 'APR'])->pluck('id', 'code');
        $audit = DB::table('permissions')->where('key', 'foundation.audit.read')->value('id');
        $areas = DB::table('permissions')->where('key', 'admin.areas.manage')->value('id');
        // A state the guard never allows, planted with the guard off: ADM lost the audit log, OPS the area screen.
        AdminGrants::unguarded(function () use ($roles, $audit, $areas): void {
            DB::table('role_permissions')->where(['role_id' => $roles['ADM'], 'permission_id' => $audit])->delete();
            DB::table('role_permissions')->where(['role_id' => $roles['OPS'], 'permission_id' => $areas])->delete();
        });
        $before = $roles->map(fn (string $id): ?string => ETag::of('roles', $id))->all();

        $this->seed(PermissionCatalogueSeeder::class);

        expect(DB::table('role_permissions')->where(['role_id' => $roles['ADM'], 'permission_id' => $audit])->exists())->toBeTrue()
            ->and(DB::table('role_permissions')->where(['role_id' => $roles['OPS'], 'permission_id' => $areas])->exists())->toBeFalse()
            ->and(ETag::of('roles', $roles['ADM']))->not->toBe($before['ADM'])
            ->and(ETag::of('roles', $roles['OPS']))->toBe($before['OPS'])
            ->and(ETag::of('roles', $roles['APR']))->toBe($before['APR']);
    });

    it('moves no role version on a run that changes no grant, and leaves the seed flag off', function (): void {
        $before = DB::table('roles')->orderBy('code')->pluck('id', 'code')->map(fn (string $id): ?string => ETag::of('roles', $id))->all();

        $this->seed(PermissionCatalogueSeeder::class);

        expect(DB::table('roles')->orderBy('code')->pluck('id', 'code')->map(fn (string $id): ?string => ETag::of('roles', $id))->all())->toBe($before)
            ->and((string) DB::scalar("SELECT coalesce(current_setting('dorodi.permission_seed', true), '')"))->toBeIn(['', 'off']);
    });

    it('gives a permission row it creates its seed grants in the same run, and moves the version of those roles only (R21)', function (): void {
        $id = DB::table('permissions')->where('key', 'foundation.audit.read')->value('id');
        $holders = DB::table('role_permissions')->where('permission_id', $id)->pluck('role_id')->all();
        AdminGrants::unguarded(fn () => DB::table('role_permissions')->where('permission_id', $id)->delete());
        DB::table('permissions')->where('id', $id)->delete();
        $before = DB::table('roles')->pluck('id')->mapWithKeys(fn (string $role): array => [$role => ETag::of('roles', $role)])->all();

        $this->seed(PermissionCatalogueSeeder::class);

        expect(permsDbGrants())->toBe(permsSeedGrants())->and($holders)->not->toBe([]);
        foreach ($before as $role => $version) {
            expect(ETag::of('roles', $role) !== $version)->toBe(in_array($role, $holders, true));
        }
    });

    it('is part of the reference data that db:seed writes', function (): void {
        AdminGrants::unguarded(fn () => DB::table('role_permissions')->delete());
        DB::table('permissions')->delete();

        $this->seed();

        expect(DB::table('permissions')->count())->toBe(count(permsMatrix()))
            ->and(permsDbGrants())->toBe(permsSeedGrants());
    });
});

describe('words and alias pairs of the role editor (plan-WP-09 decisions 33 and 50, group B)', function (): void {
    beforeEach(function (): void {
        $this->seed(PermissionCatalogueSeeder::class);
    });

    it('names every key of the catalogue in Bangla and in English, and no key that is not in it', function (): void {
        $keys = array_map(fn (array $row): string => 'permissions.'.$row['key'], permsMatrix());
        sort($keys);

        foreach (['bn', 'en'] as $locale) {
            /** @var array<string, string> $words */
            $words = json_decode((string) file_get_contents(lang_path("json/permissions/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
            $named = array_keys($words);
            sort($named);

            expect($named)->toBe($keys, $locale);
            foreach ($words as $key => $text) {
                expect(trim($text))->not->toBe('', "{$locale} {$key}")->and($text)->not->toBe($key);
            }
        }

        $bn = json_decode((string) file_get_contents(lang_path('json/permissions/bn.json')), true, flags: JSON_THROW_ON_ERROR);
        $en = json_decode((string) file_get_contents(lang_path('json/permissions/en.json')), true, flags: JSON_THROW_ON_ERROR);
        // Bangla is written per key, not the English copied over.
        expect(count(array_filter($keys, fn (string $key): bool => $bn[$key] === $en[$key])))->toBe(0);
    });

    it('gives the two keys of each alias pair the same letters, and seeds no role one key of a pair without the other', function (): void {
        $pairs = [['admin.web_pages.edit', 'web.pages.edit'], ['admin.clinical_rules.manage', 'prescriptions.medicine_rules.edit']];
        $letters = array_column(permsMatrix(), 'letters', 'key');

        expect(PermissionAliases::PAIRS)->toEqualCanonicalizing($pairs);
        foreach ($pairs as [$first, $second]) {
            expect($letters[$first])->toBe($letters[$second], "{$first} {$second}");
            $holders = fn (string $key): array => DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
                ->where('permissions.key', $key)->orderBy('role_permissions.role_id')->pluck('role_permissions.role_id')->all();
            expect($holders($first))->toBe($holders($second))->and($holders($first))->not->toBe([]);
        }
    });
});
