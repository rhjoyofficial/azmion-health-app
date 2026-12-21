<?php

declare(strict_types=1);

use App\Core\Ledger\Book;
use App\Core\Ledger\BookBalances;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerAccounts;
use App\Core\Ledger\LedgerPoster;
use App\Core\Settings\ConfirmWarning;
use App\Core\Settings\Models\SettingChange;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Settings\Warnings\InstantQueueRefundWarning;
use App\Core\Settings\Warnings\SignInLimitStricterWarning;
use App\Core\Settings\Warnings\TokenValueWarning;
use App\Core\Settings\WarningText;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\ChartOfAccountsSeeder;
use Illuminate\Support\Str;
use Tests\Support\SettingsFixtures;

/*
 * plan-WP-09 decision 8: the confirm dialog warns and never blocks. spec/08 check 9 (refunds.instant_queue_timeout_bp
 * below 10000), check 13 (tokens.per_taka: the taka value of every outstanding token at the old and the new rate, from
 * Ledger\BookBalances::outstanding()) and, decision 52 (b), one of the 13 sign-in limits set stricter than its catalogue
 * default. preview() returns the checked value, the effect, the cross-check problems and the warnings, and saves nothing.
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::boot();
    $this->settings = app(SettingsService::class);
});

/** @return list<string> the warnings as English text */
function confirmWarningTexts(SettingsService $settings, string $key, mixed $value): array
{
    app()->setLocale('en');

    return array_map(fn (WarningText $warning): string => $warning->text(), $settings->warnings($key, $value, SettingScope::global()));
}

it('registers the three warnings with the container tag', function (): void {
    $tagged = array_map(fn (object $warning): string => $warning::class, iterator_to_array(app()->tagged(SettingsService::CONFIRM_WARNINGS)));

    expect($tagged)->toContain(InstantQueueRefundWarning::class, TokenValueWarning::class, SignInLimitStricterWarning::class);
    foreach (app()->tagged(SettingsService::CONFIRM_WARNINGS) as $warning) {
        expect($warning)->toBeInstanceOf(ConfirmWarning::class);
    }
});

it('warns when the instant queue refund goes below 100 % (check 9), and not at 100 %', function (): void {
    expect(confirmWarningTexts($this->settings, 'refunds.instant_queue_timeout_bp', 9000))
        ->toBe(['Below 100 %: a patient whose instant consult never started gets back only 90% of the fee.'])
        ->and(confirmWarningTexts($this->settings, 'refunds.instant_queue_timeout_bp', 10000))->toBe([]);
});

it('sums the outstanding tokens of every holder from the ledger (BookBalances)', function (): void {
    (new ChartOfAccountsSeeder)->run();
    $accounts = app(LedgerAccounts::class);
    $poster = app(LedgerPoster::class);
    foreach ([700, 500] as $tokens) {
        $poster->post(Book::RewardTokens, EntryKind::TokenEarn, 'lot', (string) Str::uuid7(), [
            JournalLine::debit($accounts->shared('T1000-tokens-issued'), $tokens),
            JournalLine::credit($accounts->forOwner('T2000-user-tokens', 'user', (string) User::factory()->create()->id), $tokens),
        ]);
    }

    expect(app(BookBalances::class)->outstanding(Book::RewardTokens))->toBe(1200);

    // 1200 tokens at 120 a taka are 10 taka; at 60 a taka 20 taka (check 13).
    expect(confirmWarningTexts($this->settings, 'tokens.per_taka', 60))
        ->toBe(['The 1200 outstanding tokens are worth 10৳ now and 20৳ at the new rate.'])
        ->and(confirmWarningTexts($this->settings, 'tokens.per_taka', 120))->toBe([]);
});

it('shows the token values even when no token is outstanding', function (): void {
    expect(app(BookBalances::class)->outstanding(Book::RewardTokens))->toBe(0)
        ->and(confirmWarningTexts($this->settings, 'tokens.per_taka', 100))
        ->toBe(['The 0 outstanding tokens are worth 0৳ now and 0৳ at the new rate.']);
});

it('warns when a sign-in limit is set stricter than its default, and not when looser or equal', function (string $key, mixed $value, bool $warns): void {
    $expected = $warns ? ['Stricter than the default: people may be locked out of sign-in'] : [];

    expect(confirmWarningTexts($this->settings, $key, $value))->toBe($expected);
})->with([
    'fewer PIN tries' => ['pin.max_attempts', 3, true],
    'more PIN tries' => ['pin.max_attempts', 7, false],
    'the default' => ['pin.max_attempts', 5, false],
    'a longer PIN lock' => ['pin.lock_minutes', 60, true],
    'a shorter PIN lock' => ['pin.lock_minutes', 10, false],
    'a shorter code life' => ['otp.valid_minutes', 3, true],
    'fewer code tries' => ['otp.max_attempts', 4, true],
    'fewer daily lock tries' => ['pin.daily_lock_attempts', 6, true],
    'fewer PIN resets' => ['pin.resets_per_7_days', 2, true],
    'a shorter patient session' => ['sessions.mobile_max_days', ['patient' => 30, 'doctor' => 30], true],
    'a longer session' => ['sessions.mobile_max_days', ['patient' => 120, 'doctor' => 30], false],
    'a shorter idle time' => ['sessions.mobile_idle_days', ['patient' => 30, 'doctor' => 3], true],
    'fewer PIN checks per account' => ['rate_limits.pin_verify', ['per_account' => [3, 30], 'per_ip' => [60, 60]], true],
    'the same count over a longer window' => ['rate_limits.pin_verify', ['per_account' => [5, 60], 'per_ip' => [60, 60]], true],
    'a faster rate' => ['rate_limits.pin_verify', ['per_account' => [5, 15], 'per_ip' => [60, 60]], false],
    'second step per IP' => ['rate_limits.second_step', ['per_account' => [5, 30], 'per_ip' => [30, 60]], true],
    'code sends per device' => ['rate_limits.otp_send', ['per_device' => [5, 60], 'per_ip' => [60, 60], 'per_phone' => [5, 60]], true],
    'code checks per phone' => ['rate_limits.otp_verify', ['per_phone' => [5, 30], 'per_ip' => [60, 60]], false],
    'authenticator per account' => ['rate_limits.two_factor', ['per_account' => [2, 5], 'per_ip' => [60, 60]], true],
    'a key outside the 13' => ['rate_limits.api', [60, 1], false],
]);

it('gives the warnings in Bangla too', function (): void {
    app()->setLocale('bn');
    $texts = array_map(fn (WarningText $w): string => $w->text(), $this->settings->warnings('pin.max_attempts', 3, SettingScope::global()));

    expect($texts)->toBe(['ডিফল্টের চেয়ে কড়া: অনেকে সাইন ইন করতে আটকে যেতে পারেন']);
});

it('previews a value: checked, its effect, problems and warnings, and saves nothing', function (): void {
    $preview = $this->settings->preview('pin.max_attempts', 3, SettingScope::global());

    expect($preview['value'])->toBe(3)
        ->and($preview['effect'])->toBe('now')
        ->and($preview['effectiveFrom']->equalTo($this->clock->now()))->toBeTrue()
        ->and($preview['problems'])->toBe([])
        ->and(array_map(fn (WarningText $w): string => $w->key, $preview['warnings']))->toBe(['admin_settings.warning.sign_in_stricter'])
        ->and(SettingChange::query()->count())->toBe(0);
});

it('previews the problems of a value without throwing: type, scheduling and cross checks', function (): void {
    $this->settings->set('uploads.max_original_mb', 2, SettingScope::global(), 'r');

    expect($this->settings->preview('pin.max_attempts', 'three', SettingScope::global())['problems'])
        ->toBe(['pin.max_attempts must be a whole number'])
        ->and($this->settings->preview('uploads.target_kb', 3000, SettingScope::global())['problems'])
        ->toBe(['uploads.target_kb would leave the upload target (3000 KB) not below the largest original (2 MB = 2048 KB)'])
        ->and($this->settings->preview('brand.name_en', 'Dorodi Health', SettingScope::global(), CarbonImmutable::parse('2027-02-01 00:00:00'))['problems'])
        ->toBe(['brand.name_en cannot be scheduled: it takes effect now only'])
        ->and($this->settings->preview('uploads.target_kb', 1000, SettingScope::global(), CarbonImmutable::parse('2027-02-01 00:00:00'))['effectiveFrom']->toIso8601ZuluString())
        ->toBe('2027-02-01T00:00:00Z');
});

it('never blocks a save: a value with a warning is saved like any other', function (): void {
    $this->settings->set('pin.max_attempts', 3, SettingScope::global(), 'Tighter after an attack');

    expect($this->settings->int('pin.max_attempts'))->toBe(3);
});
