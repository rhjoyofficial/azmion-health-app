<?php

declare(strict_types=1);

use App\Core\Http\RateLimits;
use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\Support\FactorsFixtures;

/*
 * The 16 settings of the Doctors work (plan-WP-11 decision 53) and the limiter of the public doctor sign-up (decision
 * 5): the rows as decided, their words in both languages, their edges as a save meets them, and the limit as a caller
 * meets it. The table is typed by hand from the plan. The plan gives no range for the two fee bounds; the ones here are
 * the builder's choice and are named in the hand-back.
 */

/** key => [type, default, min, max, step-up class] */
const WP11K_SETTINGS = [
    'rate_limits.doctor_registration' => ['json', [10, 1440], 1, 10000, 'none'],
    'doctors.registration_open' => ['bool', true, null, null, 'none'],
    'doctors.reapply_after_days' => ['int', 30, 0, 365, 'none'],
    'doctors.draft_keep_days' => ['int', 30, 7, 180, 'none'],
    'doctors.max_specialities' => ['int', 3, 1, 10, 'none'],
    'doctors.document_max_mb' => ['int', 10, 1, 50, 'none'],
    'doctors.document_max_pages' => ['int', 30, 1, 200, 'none'],
    'doctors.document_max_valid_years' => ['int', 6, 1, 20, 'none'],
    'doctors.own_document_open_hours' => ['int', 24, 0, 720, 'none'],
    'doctors.approval.second_approver' => ['bool', false, null, null, 'role'],
    'doctors.account_recovery.second_admin_hours' => ['int', 24, 1, 168, 'role'],
    'retention.doctor_applications.rejected_days' => ['int', 180, 30, 3650, 'none'],
    'retention.doctor_applications.max_keep_years' => ['int', 5, 1, 10, 'none'],
    'payments.fee.min_taka' => ['money_taka', 50, 0, 100000, 'money'],
    'payments.fee.max_taka' => ['money_taka', 5000, 1, 100000, 'money'],
    'shifts.max_hours' => ['int', 12, 1, 24, 'none'],
];

/** @return array<string, array<string, mixed>> */
function wp11k_setting_rows(): array
{
    /** @var list<array<string, mixed>> $rows */
    $rows = require database_path('data/settings-catalogue.php');

    return array_column($rows, null, 'key');
}

it('holds the 16 rows as decided: everywhere the same value, edited by an admin, in force at once', function (string $key): void {
    [$type, $default, $min, $max, $class] = WP11K_SETTINGS[$key];
    $limiter = str_starts_with($key, 'rate_limits.');

    expect(wp11k_setting_rows()[$key] ?? null)->toMatchArray([
        'spec_row' => $limiter ? 'rate_limits.<limiter>' : null,
        'type' => $type, 'default' => $default, 'min' => $min, 'max' => $max, 'allowed' => null,
        'scopes' => ['global'], 'who' => 'settings.edit', 'effect' => 'now',
        'sensitive' => $limiter, 'step_up' => $class !== 'none', 'step_up_class' => $class,
    ]);
})->with(array_keys(WP11K_SETTINGS));

it('names each of them in English and in Bangla, with Latin digits', function (string $key): void {
    foreach (['label', 'description'] as $part) {
        $words = [];
        foreach (['en', 'bn'] as $locale) {
            /** @var array<string, string> $all */
            $all = json_decode((string) file_get_contents(lang_path("json/settings_catalogue/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
            $words[$locale] = $all["settings_catalogue.{$key}.{$part}"] ?? '';
        }
        expect($words['en'])->toMatch('/^[A-Z].{5,}$/')->not->toMatch('/\p{Bengali}/u')
            ->and($words['bn'])->toMatch('/\p{Bengali}/u')->not->toMatch('/[০-৯]/u');
    }
})->with(array_keys(WP11K_SETTINGS));

it('takes a value at each edge and refuses one step past it', function (string $key, int $low, int $high): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->actingAs(User::factory()->create());
    FactorsFixtures::allowSettings();
    $settings = app(SettingsService::class);

    foreach ([$low, $high] as $value) {
        // A shorter retention needs a second person (plan-WP-25, RetentionSecondPersonTest); the edges are what counts here.
        (str_starts_with($key, 'retention.') ? $settings->asSystem() : $settings)->set($key, $value, SettingScope::global(), 'At the edge');
        expect($settings->fresh($key))->toBe($value);
    }
    foreach ([$low - 1, $high + 1] as $value) {
        expect(fn () => $settings->set($key, $value, SettingScope::global(), 'Past the edge'))->toThrow(InvalidSettingValue::class);
    }
})->with([
    // R7 (5): never longer than retention.doctor_applications.rejected_days, 180 by default (its own top is 365).
    ['doctors.reapply_after_days', 0, 180],
    ['doctors.draft_keep_days', 7, 180],
    ['doctors.document_max_mb', 1, 50],
    ['doctors.document_max_pages', 1, 200],
    ['doctors.document_max_valid_years', 1, 20],
    ['doctors.own_document_open_hours', 0, 720],
    ['doctors.account_recovery.second_admin_hours', 1, 168],
    ['retention.doctor_applications.max_keep_years', 1, 10],
    ['shifts.max_hours', 1, 24],
]);

describe('the limit of the doctor sign-up', function (): void {
    beforeEach(function (): void {
        $this->seed(SettingDefinitionSeeder::class);
        TestClock::install('2027-01-15 06:00:00');
        RateLimits::register();
    });

    it('counts by IP only and never asks who is signed in', function (): void {
        $asked = 0;
        $key = function (string $ip) use (&$asked): string {
            $request = Request::create('/x', 'POST', server: ['REMOTE_ADDR' => $ip]);
            $request->setUserResolver(function () use (&$asked): User {
                $asked++;

                return User::factory()->create();
            });
            $limits = (RateLimiter::limiter('doctor_registration') ?? throw new RuntimeException('the limiter is not registered'))($request);
            expect($limits)->toHaveCount(1);

            return (string) $limits[0]->key;
        };

        expect($key('203.0.113.7'))->toBe($key('203.0.113.7'))
            ->and($key('203.0.113.7'))->not->toBe($key('198.51.100.9'))
            ->and($asked)->toBe(0);
    });

    it('lets ten through from one address in a day, refuses the eleventh and leaves other addresses alone', function (): void {
        Route::post('/_kit/wp11k-sign-up', fn (): string => 'started')->middleware('throttle:doctor_registration');
        $from = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/_kit/wp11k-sign-up');

        foreach (range(1, 10) as $try) {
            $from('203.0.113.7')->assertOk();
        }
        // Signing in first gives no second count.
        $this->actingAs(User::factory()->create());
        $from('203.0.113.7')->assertStatus(429)->assertJsonPath('code', 'too_many_attempts');
        $from('198.51.100.9')->assertOk();
    });

    it('takes only a pair of whole numbers of at most a day', function (mixed $value): void {
        $this->actingAs(User::factory()->create());
        FactorsFixtures::allowSettings();

        expect(fn () => app(SettingsService::class)->set('rate_limits.doctor_registration', $value, SettingScope::global(), 'Wrong shape'))
            ->toThrow(InvalidSettingValue::class);
    })->with(['an object' => [['per_ip' => [3, 1440]]], 'longer than a day' => [[3, 1441]], 'no tries' => [[0, 60]], 'a word' => ['three']]);
});
