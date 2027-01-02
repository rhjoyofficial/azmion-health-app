<?php

declare(strict_types=1);

use App\Core\Ids\SystemActor;
use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Payments\Actions\Approvals\DecideSettingValue;
use App\Modules\Payments\Models\MoneyApproval;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Architecture\Support\SourceScan;
use Tests\Support\FactorsFixtures;

/*
 * One person alone cannot make the nightly deletion take more (plan-WP-25 decision 9): a shorter time to keep something, and a weaker
 * brake, wait for a second person. A longer time and a stronger brake count at once.
 */

const W25_KEEP = 'retention.recordings.years';

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    FactorsFixtures::boot();
    [$this->ann, $this->ben] = [FactorsFixtures::user(['ADM']), FactorsFixtures::user(['ADM'])];
});

function w25p_as(User $user): SettingsService
{
    app()->forgetScopedInstances();
    FactorsFixtures::permissions(PermissionKeys::all());
    test()->actingAs($user);
    FactorsFixtures::device($user, CarbonImmutable::now());

    return app(SettingsService::class);
}

function w25p_set(User $user, string $key, int $value, ?string $from = null): void
{
    w25p_as($user)->set($key, $value, SettingScope::global(), 'The lawyer told us so.', $from === null ? null : CarbonImmutable::parse($from));
}

function w25p_value(string $key): int
{
    app()->forgetScopedInstances();

    return app(SettingsService::class)->int($key);
}

it('keeps a shorter time as a request until another person agrees, and takes a longer one at once', function (): void {
    w25p_set($this->ann, W25_KEEP, 7);
    expect(w25p_value(W25_KEEP))->toBe(7)->and(MoneyApproval::query()->count())->toBe(0)
        ->and(fn () => w25p_set($this->ann, W25_KEEP, 6))->toThrow(InvalidSettingValue::class, 'a second person must agree')
        ->and(w25p_value(W25_KEEP))->toBe(7);

    w25p_as($this->ben);
    app(DecideSettingValue::class)->handle($this->ben, MoneyApproval::query()->sole()->id, true);
    expect(w25p_value(W25_KEEP))->toBe(6)->and(DB::table('setting_changes')->where('key', W25_KEEP)->orderByDesc('version')->value('changed_by'))->toBe($this->ben->id);
});

it('asks for a second person when one of the numbers of the brake goes up, and not when it goes down', function (string $key, int $weaker, int $stronger): void {
    $before = w25p_value($key);
    expect(fn () => w25p_set($this->ann, $key, $weaker))->toThrow(InvalidSettingValue::class, 'a second person must agree')->and(w25p_value($key))->toBe($before);

    w25p_set($this->ann, $key, $stronger);
    expect(w25p_value($key))->toBe($stronger);
})->with([['retention.brake_rows', 5001, 4000], ['retention.brake_percent', 3, 1], ['retention.brake_least_rows', 11, 5]]);

it('is never planned for a later day, longer or shorter: a plan could be taken away by one person, or bring a shorter time unseen', function (string $key, int $value): void {
    expect(fn () => w25p_set($this->ann, $key, $value, '2027-02-01 00:00:00'))->toThrow(InvalidSettingValue::class, 'takes effect now only')
        ->and(fn () => app(SettingsService::class)->asSystem()->set($key, $value, SettingScope::global(), 'Test', CarbonImmutable::parse('2027-02-01 00:00:00')))
        ->toThrow(InvalidSettingValue::class, 'takes effect now only')
        ->and(MoneyApproval::query()->count())->toBe(0)->and(DB::table('setting_changes')->count())->toBe(0);
})->with(['longer' => [W25_KEEP, 7], 'shorter' => [W25_KEEP, 2], 'a weaker brake' => ['retention.brake_rows', 6000], 'a stronger brake' => ['retention.brake_rows', 100]]);

it('has one value for the whole house, so there is nothing that could be cleared', function (): void {
    $scopes = SettingDefinition::query()->where('key', 'like', 'retention.%')->get()->mapWithKeys(fn (SettingDefinition $one): array => [$one->key => $one->scopeTypes()]);
    expect($scopes->count())->toBeGreaterThan(30)->and($scopes->reject(fn (mixed $scopes): bool => $scopes === ['global'])->keys()->all())->toBe([]);

    w25p_set($this->ann, W25_KEEP, 7);
    expect(fn () => w25p_as($this->ann)->clear(W25_KEEP, SettingScope::global(), 'Back to the default'))->toThrow(InvalidSettingValue::class, 'cannot be cleared on global')
        ->and(fn () => w25p_as($this->ann)->clear(W25_KEEP, SettingScope::doctor((string) Str::uuid7()), 'Back to the default'))->toThrow(InvalidSettingValue::class, 'cannot be set per doctor')
        ->and(w25p_value(W25_KEEP))->toBe(7);
});

it('is refused by the database too, by the open door and by a line written past the service', function (): void {
    expect(fn () => DB::transaction(fn () => w25p_as($this->ann)->agreedByTwo()->set(W25_KEEP, 2, SettingScope::global(), 'The lawyer told us so.')))
        ->toThrow(QueryException::class, 'needs the agreement of a second person in the same transaction');

    $line = fn (string $key, int $value, string $from = '2027-01-15 06:00+00', array $more = []): Closure => fn () => DB::table('setting_changes')->insert([...['key' => $key, 'scope_type' => 'global',
        'action' => 'set', 'new_value' => (string) $value, 'version' => 99, 'changed_by' => $this->ann->id, 'reason' => 'x', 'effective_from' => $from, 'changed_at' => '2027-01-15 06:00+00'], ...$more]);
    schemaRefuses($line(W25_KEEP, 4), 'second person');
    foreach ([4, 9] as $value) {
        schemaRefuses($line(W25_KEEP, $value, '2027-02-01 06:00+00'), 'never planned for later');
        schemaRefuses($line(W25_KEEP, $value, '2027-02-01 06:00+00', ['changed_by' => SystemActor::ID]), 'never planned for later');
    }
    schemaRefuses($line(W25_KEEP, 9, more: ['action' => 'clear', 'new_value' => 'null']), 'one value for the whole house');
    schemaRefuses($line(W25_KEEP, 9, more: ['scope_type' => 'doctor', 'scope_id' => Doctor::factory()->create()->id]), 'one value for the whole house');
    schemaRefuses($line('retention.brake_rows', 6000), 'second person');
    $line(W25_KEEP, 6)();
    $line('retention.brake_rows', 100)();
    expect(DB::table('setting_changes')->count())->toBe(2);
});

it('stands also after older migrations of the second person ran again, and after its own way back and up', function (array $again): void {
    $shorter = fn () => DB::table('setting_changes')->insert(['key' => W25_KEEP, 'scope_type' => 'global', 'action' => 'set', 'new_value' => '4', 'version' => 99, 'changed_by' => $this->ann->id,
        'reason' => 'x', 'effective_from' => '2027-01-15 06:00+00', 'changed_at' => '2027-01-15 06:00+00']);
    $commission = fn () => DB::table('setting_changes')->insert(['key' => 'services.commission_bp', 'scope_type' => 'global', 'action' => 'set', 'new_value' => '1', 'version' => 99,
        'changed_by' => $this->ann->id, 'reason' => 'x', 'effective_from' => '2027-01-15 06:00+00', 'changed_at' => '2027-01-15 06:00+00']);
    $migrations = array_map(fn (string $name): object => require database_path("migrations/{$name}.php"), $again);
    foreach (array_reverse($migrations) as $migration) {
        $migration->down();
    }
    foreach ($migrations as $migration) {
        $migration->up();
    }

    schemaRefuses($shorter, 'needs the agreement of a second person');
    schemaRefuses($commission, 'needs the agreement of a second person');
})->with([
    'what 22a wrote' => [['2026_12_30_022000_extend_service_orders', '2026_12_31_026044_add_the_indexes_of_the_order_lists']],
    'what 14a and 22a wrote' => [['2026_12_30_014010_two_people_for_coupons_and_steps', '2026_12_30_022000_extend_service_orders',
        '2026_12_31_026044_add_the_indexes_of_the_order_lists']],
    'its own' => [['2026_12_31_025005_second_person_for_a_shorter_retention']],
]);

it('stops the migration with clear words while a change of such a setting is still planned, and deletes nothing', function (): void {
    $migration = require database_path('migrations/2026_12_31_025005_second_person_for_a_shorter_retention.php');
    $migration->down();
    $plan = ['key' => W25_KEEP, 'scope_type' => 'global', 'action' => 'set', 'new_value' => '7', 'version' => 1, 'changed_by' => $this->ann->id, 'reason' => 'x',
        'effective_from' => CarbonImmutable::parse('2090-01-01'), 'changed_at' => '2027-01-15 06:00+00'];
    DB::table('setting_changes')->insert($plan);

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, W25_KEEP)->and(DB::table('setting_changes')->count())->toBe(1);
});

it('gives nobody a way to a shorter time through the system: only the seeders and the sample data write as it, and none of them a retention setting', function (): void {
    $uses = [];
    foreach (SourceScan::serverFiles(['app', 'routes', 'config', 'database', 'bootstrap']) as $path) {
        $text = (string) file_get_contents($path);
        if (preg_match('/->asSystem\(/', $text) === 1) {
            $uses[] = basename($path);
            preg_match_all('/asSystem\(\)->set\(([^,]+),/', $text, $keys);
            expect(implode(' ', $keys[1]))->not->toContain('retention');
        }
    }
    sort($uses);

    // A new place that writes as the system has to be looked at here: it goes past the second person.
    expect($uses)->toBe(['CallSample.php', 'RuleDataSample.php', 'SettingDefinitionSeeder.php']);

    // The seeder of the settings, which a person can start on the server, leaves a changed time as it is.
    w25p_set($this->ann, W25_KEEP, 7);
    app()->forgetScopedInstances();
    $this->artisan('db:seed', ['--class' => SettingDefinitionSeeder::class])->assertSuccessful();
    expect(w25p_value(W25_KEEP))->toBe(7)->and(DB::table('setting_changes')->where('key', 'like', 'retention.%')->where('changed_by', SystemActor::ID)->count())->toBe(0);
});

it('lets the system set a shorter time from the console, as the seeders and the tests do', function (): void {
    app(SettingsService::class)->asSystem()->set(W25_KEEP, 2, SettingScope::global(), 'Test');

    expect(w25p_value(W25_KEEP))->toBe(2);
});
