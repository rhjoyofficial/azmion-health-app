<?php

declare(strict_types=1);

use App\Core\Sample\Models\SampleDataRun;
use App\Core\Sample\SampleAction;
use App\Core\Sample\SampleMode;
use App\Core\Sample\SampleRunStatus;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Core\Sample\Support\ProbeSampleData;
use Tests\Support\FactorsFixtures;

const SAMPLE_RESET_QUESTION = 'This removes every sample row. Type RESET to continue';

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);
    DB::statement('CREATE TEMP TABLE sample_probe (owner text NOT NULL)');
    ProbeSampleData::$calls = [];
    // These tests drive the runner with probes only: the real WP-05 parts (SampleDataServiceProvider, registered in
    // testing) are proven in tests/Feature/Sample/SampleDataTest.php.
    sampleCommandsClearParts();
});

/** Empty the sample data tag (the container has no public "untag"). */
function sampleCommandsClearParts(): void
{
    (fn () => $this->tags[SampleMode::DATA] = [])->call(app());
}

function registerProbes(bool $secondFails = false): void
{
    app()->bind('test.sample.a', fn (): ProbeSampleData => new ProbeSampleData('a'));
    app()->bind('test.sample.b', fn (): ProbeSampleData => new ProbeSampleData('b', fail: $secondFails));
    app()->tag(['test.sample.a', 'test.sample.b'], SampleMode::DATA);
}

function turnSampleModeOffForCommands(): void
{
    test()->actingAs(User::factory()->create());
    // WP-07 group B: set() now checks the edit permission and the step-up itself; these tests are about other things.
    FactorsFixtures::allowSettings();
    app(SettingsService::class)->set('system.sample_mode', false, SettingScope::global(), 'Going live in the test');
}

it('refuses both commands outside local and testing, and writes nothing', function (): void {
    registerProbes();
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('sample:seed')->expectsOutputToContain('APP_ENV is production')->assertExitCode(1);
    // The reset refuses before it asks for RESET.
    $this->artisan('sample:reset')->expectsOutputToContain('APP_ENV is production')->assertExitCode(1);

    expect(SampleDataRun::query()->count())->toBe(0)
        ->and(DB::table('sample_probe')->count())->toBe(0)
        ->and(ProbeSampleData::$calls)->toBe([]);
});

it('refuses both commands when system.sample_mode is off, and writes nothing', function (): void {
    registerProbes();
    turnSampleModeOffForCommands();

    $this->artisan('sample:seed')->expectsOutputToContain('system.sample_mode is off')->assertExitCode(1);
    $this->artisan('sample:reset')->expectsOutputToContain('system.sample_mode is off')->assertExitCode(1);

    expect(SampleDataRun::query()->count())->toBe(0)
        ->and(DB::table('sample_probe')->count())->toBe(0);
});

it('runs in testing with sample mode on and records the run, even when no part is registered', function (): void {
    $this->artisan('sample:seed')
        ->expectsOutputToContain('No row was written or removed')
        ->assertExitCode(0);

    $run = SampleDataRun::query()->sole();
    expect($run->action)->toBe(SampleAction::Seed)
        ->and($run->status)->toBe(SampleRunStatus::Ok)
        ->and($run->seed_version)->toBe('wp11-wp12a-wp13a-wp15b-wp23-wp18-1')
        ->and($run->started_at->toIso8601ZuluString())->toBe('2027-01-15T06:00:00Z')
        ->and($run->finished_at?->toIso8601ZuluString())->toBe('2027-01-15T06:00:00Z')
        ->and($run->counts)->toBe([])
        ->and($run->logins_file)->toBeNull();
});

it('seeds every registered module in order and records counts and the logins file', function (): void {
    registerProbes();

    $this->artisan('sample:seed')->expectsTable(['Table', 'Rows'], [['sample_probe', 4]])->assertExitCode(0);

    $run = SampleDataRun::query()->sole();
    expect(ProbeSampleData::$calls)->toBe(['seed a', 'seed b'])
        ->and($run->status)->toBe(SampleRunStatus::Ok)
        ->and($run->counts)->toBe(['sample_probe' => 4])
        ->and($run->logins_file)->toBe('storage/app/private/sample/test-logins.csv')
        ->and(DB::table('sample_probe')->count())->toBe(4);
});

it('records a failed step as failed and rolls back every module', function (): void {
    registerProbes(secondFails: true);

    $this->artisan('sample:seed')->expectsOutputToContain('probe b broke')->assertExitCode(1);

    $run = SampleDataRun::query()->sole();
    expect($run->status)->toBe(SampleRunStatus::Failed)
        ->and($run->finished_at)->not->toBeNull()
        ->and($run->counts)->toBeNull()
        ->and(DB::table('sample_probe')->count())->toBe(0);
});

it('resets only after RESET is typed, in reverse order', function (): void {
    registerProbes();
    $this->artisan('sample:seed')->assertExitCode(0);
    ProbeSampleData::$calls = [];

    $this->artisan('sample:reset')->expectsQuestion(SAMPLE_RESET_QUESTION, 'reset')->assertExitCode(1);
    expect(SampleDataRun::query()->count())->toBe(1)
        ->and(DB::table('sample_probe')->count())->toBe(4);

    $this->artisan('sample:reset')->expectsQuestion(SAMPLE_RESET_QUESTION, 'RESET')->assertExitCode(0);

    $reset = SampleDataRun::query()->where('action', 'reset')->sole();
    expect(ProbeSampleData::$calls)->toBe(['reset b', 'reset a'])
        ->and($reset->status)->toBe(SampleRunStatus::Ok)
        ->and($reset->counts)->toBe(['sample_probe' => 4])
        ->and(DB::table('sample_probe')->count())->toBe(0);
});

it('offers seed and reset as artisan commands only, never through an HTTP route', function (): void {
    expect(Artisan::all())->toHaveKeys(['sample:seed', 'sample:reset']);

    $sampleRoutes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => str_contains($route->getActionName(), 'App\\Core\\Sample')
            || (str_contains($route->uri(), 'sample-data') && $route->methods() !== ['GET', 'HEAD']));
    expect($sampleRoutes)->toBeEmpty();
});
