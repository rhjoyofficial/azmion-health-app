<?php

declare(strict_types=1);

use App\Core\Http\Middleware\MarkHttpRequest;
use App\Core\Ids\SystemActor;
use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Settings\StepUpRequired;
use App\Core\Time\TestClock;
use App\Modules\Foundation\Support\PermissionKeys;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\AiVendorSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\FactorsFixtures;

/*
 * SettingsService::set() enforces the edit permission and the step-up itself (plan-WP-07 decision 31, R23), over every
 * definition of the catalogue: each needs_step_up row refuses without a fresh step-up and passes with one; every
 * other row passes without; every row refuses a user lacking its own edit permission. The value written is the
 * definition's default (always valid, and it keeps every cross-setting check true). Seeders and jobs use asSystem(),
 * which works only in the console and never during an HTTP request.
 */

/** @var list<array{key: string, step_up: bool, who: string}> $settingsEnforcementCatalogue */
$settingsEnforcementCatalogue = require dirname(__DIR__, 4).'/database/data/settings-catalogue.php';
$settingsEnforcementStepUp = count(array_filter($settingsEnforcementCatalogue, fn (array $row): bool => $row['step_up'] === true));
$settingsEnforcementOthers = count($settingsEnforcementCatalogue) - $settingsEnforcementStepUp;
$settingsEnforcementAll = count($settingsEnforcementCatalogue);

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    FactorsFixtures::boot();
    $this->seed(AiVendorSeeder::class); // ai.adapter.* defaults must name active vendors
    $this->editor = FactorsFixtures::user(['ADM']);
    $this->actingAs($this->editor);
    FactorsFixtures::permissions(PermissionKeys::all());
    // brand.logo_file must name a live uploaded logo (BrandLogoFile, plan-WP-09 decision 25): the row of the id below.
    DB::table('files')->insert(['id' => '019b1000-0000-7000-8000-00000000f11e', 'bucket' => 'public-media', 'object_key' => 'brand/'.'019b1000-0000-7000-8000-00000000f11e', 'mime' => 'image/png',
        'size_bytes' => 10, 'sha256' => DB::raw("decode(repeat('ab', 32), 'hex')"), 'encryption' => 'none']);
});

/**
 * Every definition with its default value, by whether it needs a step-up. A nullable file setting whose default is
 * null (brand.logo_file) gets a file id instead: `settings.value` is NOT NULL, so writing null back is refused by the
 * database (noted for the lead; not a permission question).
 *
 * @return list<array{0: string, 1: mixed, 2: string}> key, default value, edit permission
 */
function settingsEnforcementRows(?bool $stepUp = null): array
{
    return SettingDefinition::query()->orderBy('key')
        ->when($stepUp !== null, fn ($query) => $query->where('needs_step_up', $stepUp))
        ->get()->map(fn (SettingDefinition $definition): array => [
            $definition->key,
            $definition->default_value ?? ($definition->type->value === 'file' ? '019b1000-0000-7000-8000-00000000f11e' : null),
            $definition->edit_permission,
        ])
        ->values()->all();
}

it("refuses each of the {$settingsEnforcementStepUp} needs_step_up settings without a fresh step-up and accepts it with one", function () use ($settingsEnforcementStepUp): void {
    $rows = settingsEnforcementRows(true);
    expect($rows)->toHaveCount($settingsEnforcementStepUp);
    $device = FactorsFixtures::device($this->editor, CarbonImmutable::now()->subMinutes(10));

    foreach ($rows as [$key, $value]) {
        DB::table('device_sessions')->where('id', $device->id)->update(['step_up_at' => $this->clock->now()->subMinutes(10)->format('Y-m-d H:i:s.uP')]);
        expect(fn () => app(SettingsService::class)->set($key, $value, SettingScope::global(), 'Enforcement test'))
            ->toThrow(StepUpRequired::class, "step_up_required: {$key}");
        expect(DB::table('setting_changes')->where('key', $key)->count())->toBe(0, "{$key} was written without a step-up");

        DB::table('device_sessions')->where('id', $device->id)->update(['step_up_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);
        if (in_array($key, SettingsService::SECOND_PERSON_KEYS, true)) {
            // plan-WP-13 decision 47: one person only asks; SettingSecondPersonTest has the rest.
            expect(fn () => app(SettingsService::class)->set($key, $value, SettingScope::global(), 'Enforcement test'))->toThrow(InvalidSettingValue::class, 'a second person must agree');
            expect(DB::table('money_approvals')->where('kind', 'setting_value')->where('payload->key', $key)->where('requested_by', $this->editor->id)->count())->toBe(1, $key);

            continue;
        }
        app(SettingsService::class)->set($key, $value, SettingScope::global(), 'Enforcement test');
        expect(DB::table('setting_changes')->where('key', $key)->where('changed_by', $this->editor->id)->count())->toBe(1, $key);
        $this->clock->advance('1 second');
    }
});

it('asks a fresh step-up, class role, for each of the 13 sign-in limits (plan-WP-09 decision 52 a)', function (string $key): void {
    $definition = SettingDefinition::query()->findOrFail($key);
    FactorsFixtures::device($this->editor, CarbonImmutable::now()->subMinutes(10));

    expect($definition->needs_step_up)->toBeTrue()
        ->and(DB::table('setting_definitions')->where('key', $key)->value('step_up_class'))->toBe('role')
        ->and(fn () => app(SettingsService::class)->set($key, $definition->default_value, SettingScope::global(), 'Loosen the limit'))
        ->toThrow(StepUpRequired::class, "step_up_required: {$key}");
})->with([
    'otp.valid_minutes', 'otp.max_attempts', 'pin.max_attempts', 'pin.lock_minutes', 'pin.daily_lock_attempts',
    'pin.resets_per_7_days', 'rate_limits.otp_send', 'rate_limits.otp_verify', 'rate_limits.pin_verify',
    'rate_limits.second_step', 'rate_limits.two_factor', 'sessions.mobile_max_days', 'sessions.mobile_idle_days',
]);

it("accepts each of the {$settingsEnforcementOthers} other settings without any step-up", function () use ($settingsEnforcementOthers): void {
    $rows = settingsEnforcementRows(false);
    expect($rows)->toHaveCount($settingsEnforcementOthers);

    foreach ($rows as [$key, $value]) {
        app(SettingsService::class)->set($key, $value, SettingScope::global(), 'Enforcement test');
        expect(DB::table('setting_changes')->where('key', $key)->count())->toBe(1, $key);
        $this->clock->advance('1 second');
    }
});

it("refuses each of the {$settingsEnforcementAll} settings for a user lacking its edit permission, even with a fresh step-up", function () use ($settingsEnforcementAll): void {
    $rows = settingsEnforcementRows();
    expect($rows)->toHaveCount($settingsEnforcementAll);
    FactorsFixtures::device($this->editor, CarbonImmutable::now());

    foreach ($rows as [$key, $value, $permission]) {
        FactorsFixtures::permissions(array_values(array_diff(PermissionKeys::all(), [$permission])));
        expect(fn () => app(SettingsService::class)->set($key, $value, SettingScope::global(), 'Enforcement test'))
            ->toThrow(AuthorizationException::class, $permission);
        expect(DB::table('setting_changes')->where('key', $key)->count())->toBe(0, $key);
    }
});

it('checks the permission before the step-up: a user who may not edit is never asked to confirm it is them', function (): void {
    FactorsFixtures::permissions([]);

    expect(fn () => app(SettingsService::class)->set('two_step.roles_may_disable', ['PAT'], SettingScope::global(), 'x'))
        ->toThrow(AuthorizationException::class);
});

it('refuses a user whose permission is only another settings key (no catalogue key is a wildcard)', function (): void {
    FactorsFixtures::permissions([PermissionKeys::SETTINGS_EDIT_CONTENT]);
    FactorsFixtures::device($this->editor, CarbonImmutable::now());

    expect(fn () => app(SettingsService::class)->set('pin.max_attempts', 6, SettingScope::global(), 'x'))->toThrow(AuthorizationException::class);
});

it('lets the console write as the system actor without a user, a permission or a step-up (seeders, sample:seed, jobs)', function (): void {
    auth()->logout();
    FactorsFixtures::permissions([]);

    app(SettingsService::class)->asSystem()->set('two_step.roles_may_disable', ['PAT', 'FAD'], SettingScope::global(), 'Seeded');

    expect(DB::table('setting_changes')->where('key', 'two_step.roles_may_disable')->value('changed_by'))->toBe(SystemActor::ID)
        ->and(DB::table('settings')->where('key', 'two_step.roles_may_disable')->value('updated_by'))->toBe(SystemActor::ID);
});

it('leaves the service itself unchanged by asSystem(): the next plain set() is checked again', function (): void {
    $settings = app(SettingsService::class);
    $settings->asSystem()->set('pin.max_attempts', 6, SettingScope::global(), 'Seeded');
    FactorsFixtures::permissions([]);

    expect(fn () => $settings->set('pin.max_attempts', 7, SettingScope::global(), 'x'))->toThrow(AuthorizationException::class);
});

it('refuses asSystem() during an HTTP request, whatever the route calls (R23, through a real request)', function (): void {
    Route::middleware(MarkHttpRequest::class)->get('/_test/settings-as-system', function () {
        app(SettingsService::class)->asSystem()->set('pin.max_attempts', 6, SettingScope::global(), 'From a route');

        return response('written');
    });
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/_test/settings-as-system'))->toThrow(LogicException::class, 'never during an HTTP request');
    expect(DB::table('setting_changes')->where('key', 'pin.max_attempts')->count())->toBe(0);
});

it('still refuses a write with nobody signed in and no asSystem()', function (): void {
    auth()->logout();

    expect(fn () => app(SettingsService::class)->set('pin.max_attempts', 6, SettingScope::global(), 'x'))
        ->toThrow(LogicException::class, 'signed-in user only');
});
