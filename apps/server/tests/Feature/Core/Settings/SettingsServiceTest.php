<?php

declare(strict_types=1);

use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\Models\Setting;
use App\Core\Settings\Models\SettingChange;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Settings\UnknownSetting;
use App\Core\Settings\WrongSettingType;
use App\Core\Time\TestClock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\FactorsFixtures;
use Tests\Support\ScopeTargetFixtures;

const SETTINGS_TEST_DOCTOR = '0193b3a0-7c4e-7a1b-9c3d-00000000000d';
const SETTINGS_TEST_OTHER_DOCTOR = '0193b3a0-7c4e-7a1b-9c3d-0000000000dd';
const SETTINGS_TEST_SPECIALITY = '0193b3a0-7c4e-7a1b-9c3d-00000000005e';
const SETTINGS_TEST_AREA = '0193b3a0-7c4e-7a1b-9c3d-0000000000a0';
const SETTINGS_TEST_ROLE = '0193b3a0-7c4e-7a1b-9c3d-0000000000f0';

beforeEach(function (): void {
    // A serializing store (CLAUDE.md trap: the array cache hides serialization bugs), in a folder of its own. The cache
    // itself is proven with real commits in tests/Feature/Schema/Concurrency/SettingsCacheCommittedTest.php (plan-WP-09
    // decision 5b: inside the RefreshDatabase transaction no read is stored); the cases here hold the behaviour.
    $this->cacheDir = storage_path('framework/cache/test-settings-'.bin2hex(random_bytes(4)));
    config(['cache.default' => 'file', 'cache.stores.file.path' => $this->cacheDir]);

    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);
    // plan-WP-09 decision 6: an override names a real target.
    ScopeTargetFixtures::make(
        doctors: [SETTINGS_TEST_DOCTOR, SETTINGS_TEST_OTHER_DOCTOR],
        specialities: [SETTINGS_TEST_SPECIALITY],
        areas: [SETTINGS_TEST_AREA],
        roles: [SETTINGS_TEST_ROLE],
    );

    // A test-only definition that may live at every scope level.
    DB::table('setting_definitions')->insert([
        'key' => 'test.minutes', 'group' => 'test', 'type' => 'int', 'default_value' => '15',
        'min_value' => '5', 'max_value' => '60', 'scope_types' => '{global,speciality,doctor,area,role}',
        'edit_permission' => 'settings.edit', 'takes_effect' => 'new_records', 'is_sensitive' => false,
        'description_en' => 'Test only',
    ]);

    $this->admin = User::factory()->create();
    $this->actingAs($this->admin);
    // WP-07 group B: set() now checks the edit permission and the step-up itself; these tests are about other things.
    FactorsFixtures::allowSettings();
    $this->settings = app(SettingsService::class);
});

afterEach(function (): void {
    File::deleteDirectory($this->cacheDir);
});

it('serves the definition default, typed, when nothing was saved', function (): void {
    expect($this->settings->bool('system.sample_mode'))->toBeTrue()
        ->and($this->settings->enum('lang.digits'))->toBe('latin')
        ->and($this->settings->int('files.url_minutes'))->toBe(5)
        ->and($this->settings->list('uploads.allowed_types'))->toContain('application/pdf')
        ->and($this->settings->get('retention.audit_logs.years'))->toBe(7);
});

it('falls back doctor > speciality > area > role > global > default', function (): void {
    $everything = SettingScope::lookup(doctor: SETTINGS_TEST_DOCTOR, speciality: SETTINGS_TEST_SPECIALITY, area: SETTINGS_TEST_AREA, role: SETTINGS_TEST_ROLE);
    expect($this->settings->int('test.minutes', $everything))->toBe(15);

    $this->settings->set('test.minutes', 20, SettingScope::global(), 'base');
    $this->settings->set('test.minutes', 25, SettingScope::role(SETTINGS_TEST_ROLE), 'role');
    expect($this->settings->int('test.minutes', $everything))->toBe(25);

    $this->settings->set('test.minutes', 30, SettingScope::area(SETTINGS_TEST_AREA), 'area');
    expect($this->settings->int('test.minutes', $everything))->toBe(30);

    $this->settings->set('test.minutes', 35, SettingScope::speciality(SETTINGS_TEST_SPECIALITY), 'speciality');
    expect($this->settings->int('test.minutes', $everything))->toBe(35);

    $this->settings->set('test.minutes', 40, SettingScope::doctor(SETTINGS_TEST_DOCTOR), 'doctor');
    expect($this->settings->int('test.minutes', $everything))->toBe(40)
        ->and($this->settings->int('test.minutes', SettingScope::lookup(doctor: SETTINGS_TEST_OTHER_DOCTOR, speciality: SETTINGS_TEST_SPECIALITY)))->toBe(35)
        ->and($this->settings->int('test.minutes', SettingScope::lookup(doctor: SETTINGS_TEST_OTHER_DOCTOR)))->toBe(20)
        ->and($this->settings->int('test.minutes'))->toBe(20);
});

it('refuses to read a setting as another type, or a key that is not defined', function (): void {
    expect(fn () => $this->settings->int('system.sample_mode'))->toThrow(WrongSettingType::class, 'system.sample_mode is a bool setting, not int')
        ->and(fn () => $this->settings->bool('files.url_minutes'))->toThrow(WrongSettingType::class)
        ->and(fn () => $this->settings->string('lang.digits'))->toThrow(WrongSettingType::class)
        ->and(fn () => $this->settings->json('uploads.allowed_types'))->toThrow(WrongSettingType::class)
        ->and(fn () => $this->settings->get('no.such.key'))->toThrow(UnknownSetting::class)
        ->and(fn () => $this->settings->set('no.such.key', 1, SettingScope::global(), 'x'))->toThrow(UnknownSetting::class);
});

it('refuses an invalid change and writes nothing', function (string $key, mixed $value, SettingScope $scope, string $reason, string $why): void {
    expect(fn () => $this->settings->set($key, $value, $scope, $reason))->toThrow(InvalidSettingValue::class, $why)
        ->and(Setting::query()->count())->toBe(0)
        ->and(SettingChange::query()->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'setting.changed')->count())->toBe(0);
})->with([
    'above max' => ['files.url_minutes', 61, SettingScope::global(), 'r', 'files.url_minutes must be at most 60'],
    'fraction' => ['files.url_minutes', 5.5, SettingScope::global(), 'r', 'must be a whole number'],
    'not in enum' => ['lang.digits', 'roman', SettingScope::global(), 'r', 'must be one of: latin, bangla'],
    'type outside the safe list' => ['uploads.allowed_types', ['application/x-msdownload'], SettingScope::global(), 'r', 'may not hold'],
    'empty list' => ['uploads.allowed_types', [], SettingScope::global(), 'r', 'at least 1 items'],
    'scope the definition does not allow' => ['files.url_minutes', 10, SettingScope::doctor(SETTINGS_TEST_DOCTOR), 'r', 'cannot be set per doctor'],
    'no reason' => ['files.url_minutes', 10, SettingScope::global(), '  ', 'needs a reason'],
]);

it('refuses a change dated in the past', function (): void {
    expect(fn () => $this->settings->set('files.url_minutes', 10, SettingScope::global(), 'r', CarbonImmutable::parse('2027-01-15 05:59:59')))
        ->toThrow(InvalidSettingValue::class, 'cannot take effect in the past');
});

it('needs a signed-in user to change a setting', function (): void {
    auth()->logout();

    expect(fn () => $this->settings->set('files.url_minutes', 10, SettingScope::global(), 'r'))
        ->toThrow(LogicException::class, 'signed-in user');
});

it('writes the value, the history and the audit row in one go', function (): void {
    $this->settings->set('files.url_minutes', 10, SettingScope::global(), 'Slow phones need longer links');
    $this->clock->advance('1 hour');
    $this->settings->set('files.url_minutes', 15, SettingScope::global(), 'Still too short');

    $row = Setting::query()->where('key', 'files.url_minutes')->sole();
    expect($row->value)->toBe(15)
        ->and($row->version)->toBe(2)
        ->and($row->scope_type)->toBe('global')
        ->and($row->scope_id)->toBeNull()
        ->and($row->updated_by)->toBe($this->admin->id);

    $changes = SettingChange::query()->orderBy('version')->get();
    expect($changes)->toHaveCount(2)
        ->and($changes[0]->old_value)->toBeNull()
        ->and($changes[0]->new_value)->toBe(10)
        ->and($changes[1]->old_value)->toBe(10)
        ->and($changes[1]->new_value)->toBe(15)
        ->and($changes[1]->version)->toBe(2)
        ->and($changes[1]->changed_by)->toBe($this->admin->id)
        ->and($changes[1]->reason)->toBe('Still too short')
        ->and($changes[1]->changed_at->toIso8601String())->toBe('2027-01-15T07:00:00+00:00')
        ->and($changes[1]->effective_from->toIso8601String())->toBe('2027-01-15T07:00:00+00:00');

    $audit = DB::table('audit_logs')->where('action', 'setting.changed')->orderBy('occurred_at')->get();
    expect($audit)->toHaveCount(2)
        ->and($audit[1]->subject_type)->toBe('settings')
        ->and($audit[1]->subject_id)->toBe($row->id)
        ->and($audit[1]->actor_user_id)->toBe($this->admin->id)
        ->and($audit[1]->reason)->toBe('Still too short')
        ->and(json_decode((string) $audit[1]->before, true))->toBe(['value' => 10])
        ->and(json_decode((string) $audit[1]->after, true)['value'])->toBe(15);
});

it('keeps the history append-only in the database', function (): void {
    $this->settings->set('files.url_minutes', 10, SettingScope::global(), 'r');

    // Each attempt in its own savepoint, so the first refusal does not abort the test's transaction.
    expect(fn () => DB::transaction(fn () => DB::table('setting_changes')->update(['reason' => 'rewritten'])))
        ->toThrow(QueryException::class, 'append-only')
        ->and(fn () => DB::transaction(fn () => DB::table('setting_changes')->delete()))
        ->toThrow(QueryException::class, 'append-only')
        ->and(fn () => DB::transaction(fn () => DB::statement('TRUNCATE setting_changes')))
        ->toThrow(QueryException::class, 'append-only table setting_changes: TRUNCATE refused')
        ->and(SettingChange::query()->sole()->reason)->toBe('r');
});

it('refuses a negative or fractional money or bp value in the database too', function (string $type, string $value): void {
    DB::table('setting_definitions')->insert([
        'key' => "test.{$type}", 'group' => 'test', 'type' => $type, 'default_value' => '0',
        'scope_types' => '{global}', 'edit_permission' => 'settings.edit', 'takes_effect' => 'now',
        'is_sensitive' => true, 'description_en' => 'Test only',
    ]);

    expect(fn () => DB::table('settings')->insert([
        'key' => "test.{$type}", 'scope_type' => 'global', 'value' => $value, 'version' => 1, 'updated_by' => $this->admin->id,
    ]))->toThrow(QueryException::class, 'refused');
})->with([
    'negative taka' => ['money_taka', '-5'],
    'fractional taka' => ['money_taka', '12.5'],
    'taka as text' => ['money_taka', '"500"'],
    'bp above 100%' => ['bp', '10001'],
    'negative bp' => ['bp', '-1'],
]);

it('does not serve a future value before its time, then serves it with no job', function (): void {
    $this->settings->set('files.url_minutes', 10, SettingScope::global(), 'now');
    $this->settings->set('files.url_minutes', 20, SettingScope::global(), 'from tomorrow', CarbonImmutable::parse('2027-01-16 00:00:00'));

    expect($this->settings->int('files.url_minutes'))->toBe(10);

    $this->clock->set('2027-01-15 23:59:59');
    expect($this->settings->int('files.url_minutes'))->toBe(10);

    $this->clock->set('2027-01-16 00:00:00');
    expect($this->settings->int('files.url_minutes'))->toBe(20)
        ->and($this->settings->fresh('files.url_minutes', at: CarbonImmutable::parse('2027-01-15 12:00:00')))->toBe(10);
});

it('serves a change made now right away under a clock with microseconds', function (): void {
    // .7 s: a column rounded to the second would store 06:00:01, half a second in the future.
    $this->clock->set('2027-01-15 06:00:00.700000');

    $this->settings->set('files.url_minutes', 10, SettingScope::global(), 'now');

    expect($this->settings->int('files.url_minutes'))->toBe(10)
        ->and(SettingChange::query()->sole()->effective_from->format('Y-m-d H:i:s.u'))->toBe('2027-01-15 06:00:00.700000');
});

it('lets a doctor value scheduled for later leave the speciality value in force until then', function (): void {
    $scope = SettingScope::lookup(doctor: SETTINGS_TEST_DOCTOR, speciality: SETTINGS_TEST_SPECIALITY);
    $this->settings->set('test.minutes', 30, SettingScope::speciality(SETTINGS_TEST_SPECIALITY), 'speciality');
    $this->settings->set('test.minutes', 45, SettingScope::doctor(SETTINGS_TEST_DOCTOR), 'doctor from next week', CarbonImmutable::parse('2027-01-22 00:00:00'));

    expect($this->settings->int('test.minutes', $scope))->toBe(30);

    $this->clock->advance('7 days');
    expect($this->settings->int('test.minutes', $scope))->toBe(45);
});

// "Serves a cached value through a serializing store and drops it on change" moved to SettingsCacheCommittedTest
// (plan-WP-09 decision 5b): from 5b on a read inside a transaction is never stored, so only a committing test can see
// a cache hit. A change is still seen at once:
it('serves a change at once, to this service and to a new one', function (): void {
    $this->settings->set('uploads.allowed_types', ['image/png', 'application/pdf'], SettingScope::global(), 'r');
    expect($this->settings->list('uploads.allowed_types'))->toBe(['image/png', 'application/pdf']);

    $this->settings->set('uploads.allowed_types', ['image/heic'], SettingScope::global(), 'r');
    expect($this->settings->list('uploads.allowed_types'))->toBe(['image/heic'])
        ->and(app()->build(SettingsService::class)->list('uploads.allowed_types'))->toBe(['image/heic']);
});

it('never caches a value whose transaction rolls back', function (): void {
    $this->settings->set('files.url_minutes', 10, SettingScope::global(), 'r');

    try {
        DB::transaction(function (): void {
            $this->settings->set('files.url_minutes', 50, SettingScope::global(), 'r');
            // Inside its own transaction the writer sees its change, and must not put it in the shared cache.
            expect($this->settings->int('files.url_minutes'))->toBe(50);

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect($this->settings->int('files.url_minutes'))->toBe(10)
        ->and(app()->build(SettingsService::class)->int('files.url_minutes'))->toBe(10)
        ->and(SettingChange::query()->count())->toBe(1);
});

it('moves the cache token only when the change commits', function (): void {
    $tokenKey = 'core:settings:token:files.url_minutes';
    $this->settings->int('files.url_minutes');
    $before = Cache::get($tokenKey);

    DB::transaction(function () use ($tokenKey, $before): void {
        $this->settings->set('files.url_minutes', 10, SettingScope::global(), 'r');
        // Not committed yet: another process must keep reading the committed value under the old token.
        expect(Cache::get($tokenKey))->toBe($before);
    });

    expect(Cache::get($tokenKey))->toBeString()->not->toBe($before)
        ->and($this->settings->int('files.url_minutes'))->toBe(10);
});

it('refuses an upload target that is not below the largest original (spec/08 check 5)', function (): void {
    $this->settings->set('uploads.max_original_mb', 2, SettingScope::global(), 'r');

    expect(fn () => $this->settings->set('uploads.target_kb', 2048, SettingScope::global(), 'r'))
        ->toThrow(InvalidSettingValue::class, 'uploads.target_kb would leave the upload target (2048 KB) not below the largest original (2 MB = 2048 KB)');

    $this->settings->set('uploads.target_kb', 2047, SettingScope::global(), 'r');

    expect(fn () => $this->settings->set('uploads.max_original_mb', 1, SettingScope::global(), 'r'))
        ->toThrow(InvalidSettingValue::class, 'uploads.max_original_mb would leave')
        ->and($this->settings->int('uploads.target_kb'))->toBe(2047)
        ->and($this->settings->int('uploads.max_original_mb'))->toBe(2);
});

it('checks the upload pair against a change scheduled for later, too (plan-WP-05 R11)', function (): void {
    $this->settings->set('uploads.max_original_mb', 2, SettingScope::global(), 'smaller from Feb', CarbonImmutable::parse('2027-02-01 00:00:00'));

    // 3000 KB fits today's 50 MB, but a value saved now stays in force into February, when the original limit is
    // 2 MB = 2048 KB. WP-02 checked only the moment the new value took effect and let it through; R11 refuses it.
    expect(fn () => $this->settings->set('uploads.target_kb', 3000, SettingScope::global(), 'today'))
        ->toThrow(InvalidSettingValue::class, 'not below the largest original (2 MB = 2048 KB) (against uploads.max_original_mb at global, from 2027-02-01T00:00:00Z)')
        ->and(fn () => $this->settings->set('uploads.target_kb', 3000, SettingScope::global(), 'r', CarbonImmutable::parse('2027-02-02 00:00:00')))
        ->toThrow(InvalidSettingValue::class, 'not below the largest original (2 MB');

    $this->settings->set('uploads.target_kb', 2000, SettingScope::global(), 'fits both');
    expect($this->settings->int('uploads.target_kb'))->toBe(2000);
});

it('seeds the definitions from the catalogue, and reseeding keeps what an admin saved', function (): void {
    $this->settings->set('lang.digits', 'bangla', SettingScope::global(), 'Bangla screens');
    $this->seed(SettingDefinitionSeeder::class);

    // WP-02 seeded 10 kit keys; since WP-05 the seed is the whole catalogue (SettingCatalogueTest checks it row by row).
    $catalogueKeys = array_column(SettingDefinitionSeeder::catalogue(), 'key');
    sort($catalogueKeys);

    $seeded = DB::table('setting_definitions')->where('group', '!=', 'test')->pluck('key')->all();
    sort($seeded);

    expect($seeded)->toBe($catalogueKeys)
        ->and($catalogueKeys)->toContain('api.idempotency_hours', 'files.url_minutes', 'lang.digits', 'lang.number_grouping',
            'retention.access_logs.years', 'retention.audit_logs.years', 'system.sample_mode', 'uploads.allowed_types',
            'uploads.max_original_mb', 'uploads.target_kb')
        ->and($this->settings->enum('lang.digits'))->toBe('bangla')
        ->and(DB::table('setting_definitions')->where('key', 'uploads.target_kb')->value('takes_effect'))->toBe('new_records')
        ->and(DB::table('setting_definitions')->where('key', 'system.sample_mode')->value('is_sensitive'))->toBeTrue();
});

it('shows old and new setting values in clear in the audit log, never as hashes', function (): void {
    // One second apart: rows written at the same frozen instant have no defined order.
    $this->settings->set('lang.digits', 'bangla', SettingScope::global(), 'Bangla screens');
    $this->clock->advance('1 second');
    $this->settings->set('uploads.allowed_types', ['image/png'], SettingScope::global(), 'PNG only');
    $this->clock->advance('1 second');
    $this->settings->set('uploads.allowed_types', ['image/png', 'application/pdf'], SettingScope::global(), 'PDF too');

    $rows = DB::table('audit_logs')->where('action', 'setting.changed')->orderBy('occurred_at')->orderBy('id')->get();
    $before = $rows->map(fn ($row): mixed => json_decode((string) $row->before, true))->all();
    $after = $rows->map(fn ($row): mixed => json_decode((string) $row->after, true))->all();

    expect($before)->toBe([['value' => null], ['value' => null], ['value' => ['image/png']]])
        ->and($after[0])->toEqual(['value' => 'bangla', 'effective_from' => '2027-01-15T06:00:00.000000Z'])
        ->and($after[2]['value'])->toBe(['image/png', 'application/pdf'])
        ->and(implode(' ', $rows->pluck('after')->all()))->not->toContain('hmac-sha256:');
});

it('reads a nullable file setting as null until a file is set (brand.logo_file, plan-WP-05 R6)', function (): void {
    expect($this->settings->file('brand.logo_file'))->toBeNull();

    $fileId = '0193b3a0-7c4e-7a1b-9c3d-0000000010f0';
    // A live uploaded logo row (BrandLogoFile, plan-WP-09 decision 25).
    DB::table('files')->insert(['id' => $fileId, 'bucket' => 'public-media', 'object_key' => 'brand/'.$fileId, 'mime' => 'image/png',
        'size_bytes' => 10, 'sha256' => DB::raw("decode(repeat('ab', 32), 'hex')"), 'encryption' => 'none']);
    $this->settings->set('brand.logo_file', $fileId, SettingScope::global(), 'New mark');

    expect($this->settings->file('brand.logo_file'))->toBe($fileId)
        ->and(fn () => $this->settings->set('brand.logo_file', 'logo.png', SettingScope::global(), 'r'))
        ->toThrow(InvalidSettingValue::class, 'brand.logo_file must be a file id');
});

it('lists every value a key can take from a moment on, at every scope (valuesFrom, plan-WP-05 R11)', function (): void {
    $global = fn (array $values): array => array_map(fn (array $v): array => [$v['scope'], $v['from']->toIso8601ZuluString(), $v['value']], $values);
    $at = CarbonImmutable::parse('2027-01-15 06:00:00');

    // Nothing saved: the default, as the global value.
    expect($global($this->settings->valuesFrom('test.minutes', $at)))->toBe([['global', '2027-01-15T06:00:00Z', 15]]);

    $this->settings->set('test.minutes', 20, SettingScope::global(), 'base');
    $this->clock->advance('1 second');
    $this->settings->set('test.minutes', 25, SettingScope::global(), 'newer base');
    $this->settings->set('test.minutes', 40, SettingScope::doctor(SETTINGS_TEST_DOCTOR), 'doctor');
    $this->settings->set('test.minutes', 30, SettingScope::speciality(SETTINGS_TEST_SPECIALITY), 'later', CarbonImmutable::parse('2027-02-01 00:00:00'));
    $now = $this->clock->now();

    // In force on each level now (the newest global only), then every value scheduled after now.
    $values = $global($this->settings->valuesFrom('test.minutes', $now));
    expect($values)->toHaveCount(3)
        ->and($values)->toContain(['global', '2027-01-15T06:00:01Z', 25])
        ->and($values)->toContain(['doctor '.SETTINGS_TEST_DOCTOR, '2027-01-15T06:00:01Z', 40])
        ->and($values)->toContain(['speciality '.SETTINGS_TEST_SPECIALITY, '2027-02-01T00:00:00Z', 30])
        // From February the speciality value is in force, no longer scheduled.
        ->and($global($this->settings->valuesFrom('test.minutes', CarbonImmutable::parse('2027-03-01 00:00:00'))))
        ->toContain(['speciality '.SETTINGS_TEST_SPECIALITY, '2027-03-01T00:00:00Z', 30]);
});
