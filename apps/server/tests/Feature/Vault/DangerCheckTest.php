<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Core\Ui\Words;
use App\Modules\Vault\Actions\Values\RecordObservations;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Support\DangerAnswer;
use App\Modules\Vault\Support\ValueSource;
use App\Modules\Vault\Support\VaultProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AlertFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RuleSetFixtures;
use Tests\Support\VaultFixtures;

/*
 * plan-WP-18 decisions 25 to 27: a number is never saved without being checked, or without saying that it was not; and a refused number is
 * never refused in silence, because the most extreme true numbers are the ones a limit refuses.
 */

beforeEach(function (): void {
    $this->clock = AlertFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    AlertFixtures::duty();
    $this->row = fn (): array => Observation::query()->sole()->only(['is_critical', 'danger_check']);
});

it('raises an alert for a number outside the limits, and none for one on them', function (string $number, bool $isDangerous): void {
    [$saved] = AlertFixtures::type($this->user, $this->person, AlertFixtures::value('glucose', $number));

    expect(($this->row)())->toBe(['is_critical' => $isDangerous, 'danger_check' => 'checked'])
        ->and($saved->alert !== null)->toBe($isDangerous)->and(CriticalAlert::query()->count())->toBe($isDangerous ? 1 : 0);
})->with([['3', false], ['2.9999', true], ['20', false], ['20.0001', true], ['7.5', false]]);

it('keeps a value without limits, and says that it has none', function (): void {
    AlertFixtures::type($this->user, $this->person, AlertFixtures::value('weight', '61.5'));

    expect(($this->row)())->toBe(['is_critical' => false, 'danger_check' => 'no_limits']);
});

it('refuses what nobody can check, and stores nothing', function (Closure $arrange, string $code): void {
    $arrange();
    $save = fn () => AlertFixtures::type($this->user, $this->person, AlertFixtures::value('weight', '61.5'), AlertFixtures::value('glucose', '30'));

    expect(AlertFixtures::refused($save))->toBe($code)->and(Observation::query()->count())->toBe(0)->and(CriticalAlert::query()->count())->toBe(0);
})->with([
    'no danger list is active' => [fn () => DB::table('rule_sets')->where('kind', 'critical_values')->where('status', 'active')->update(['status' => 'retired']), '422 danger_check_not_ready'],
    'an old list without this line' => [fn () => AlertFixtures::publish('glucose'), '422 danger_check_not_ready'],
    'a list that knows it in another unit only' => [function (): void {
        DB::table('observation_types')->insert(['code' => 'glucose', 'unit' => 'mg/dL', 'label_bn' => 'সুগার', 'label_en' => 'Sugar', 'value_group' => 'both', 'age_dependent' => false, 'danger_limits' => 'required', 'sort_order' => 90, 'is_active' => false]);
        RuleSetFixtures::activeSet(RuleSetKind::CriticalValues, [['code' => 'glucose', 'unit' => 'mg/dL', 'low_critical' => '54', 'high_critical' => '360']]);
    }, '422 unit_not_checked'],
    'typing is shut' => [fn () => MessageFixtures::setting('vault.values_open', false), '409 values_not_open'],
]);

it('refuses a number outside what can be, with the limits in words', function (string $number): void {
    try {
        AlertFixtures::type($this->user, $this->person, AlertFixtures::value('glucose', $number));
        $refused = null;
    } catch (VaultProblem $refused) {
    }

    expect($refused?->problem)->toBe('not_plausible')->and($refused?->field)->toBe('values.0.number')
        ->and($refused?->values)->toBe(['min' => '0.5', 'max' => '60', 'unit' => 'mmol/L'])->and(Observation::query()->count())->toBe(0);
})->with(['0.4', '61', '300', '4.20001', 'seven', '']);

it('says in every refusal that nothing was saved, that no doctor has seen it, and what to do', function (string $code, string $locale, string $emergency): void {
    app()->setLocale($locale);

    expect(Words::get("vault_errors.{$code}", ['min' => '1', 'max' => '2', 'unit' => 'mmol/L']))->toEndWith($emergency)->not->toStartWith($emergency)->not->toContain('{');
})->with(['not_plausible', 'unit_not_checked', 'danger_check_not_ready', 'values_not_open', 'value_type_unknown', 'range_wrong', 'observed_in_future', 'observed_before_birth'])
    ->with([
        ['en', 'This value was not saved and no doctor has seen it. If the number is right or you feel unwell, call 999 or go to a hospital now.'],
        ['bn', 'সংখ্যাটি সেভ হয়নি, আর কোনো ডাক্তার এটি দেখেননি। সংখ্যাটি ঠিক হলে অথবা খারাপ লাগলে এখনই ৯৯৯ নম্বরে কল করুন বা হাসপাতালে যান।'],
    ]);

it('does not hold a young child against the limits of an adult, and keeps that it did not', function (string $birthDate, string $code, string $number, array $row): void {
    $child = PeopleFixtures::dependant(PeopleFixtures::group($this->person), birthDate: $birthDate);
    AlertFixtures::type($this->user, $child, AlertFixtures::value($code, $number));

    expect(($this->row)())->toBe($row)->and(CriticalAlert::query()->count())->toBe($row['is_critical'] ? 1 : 0);
})->with([
    'the pulse of a child of six' => ['2020-05-01', 'pulse', '150', ['is_critical' => false, 'danger_check' => 'age_not_covered']],
    'one day before the twelfth birthday' => ['2015-01-16', 'pulse', '150', ['is_critical' => false, 'danger_check' => 'age_not_covered']],
    'on the twelfth birthday' => ['2015-01-15', 'pulse', '150', ['is_critical' => true, 'danger_check' => 'checked']],
    'a value that is the same at every age' => ['2020-05-01', 'glucose', '30', ['is_critical' => true, 'danger_check' => 'checked']],
]);

it('counts the age on the day of the measurement', function (): void {
    $child = PeopleFixtures::dependant(PeopleFixtures::group($this->person), birthDate: '2015-01-15');
    AlertFixtures::type($this->user, $child, AlertFixtures::value('pulse', '150', CarbonImmutable::now()->subDay()));

    expect(($this->row)()['danger_check'])->toBe('age_not_covered');
});

it('calls no doctor for a dangerous value of an old report, and keeps that it was dangerous', function (int $days, int $minutes, string $answer, int $alerts): void {
    MessageFixtures::setting('alerts.value_max_age_days', $days);
    AlertFixtures::type($this->user, $this->person, AlertFixtures::value('glucose', '30', CarbonImmutable::now()->subMinutes($minutes)));

    expect(($this->row)())->toBe(['is_critical' => true, 'danger_check' => $answer])->and(CriticalAlert::query()->count())->toBe($alerts);
})->with([
    'seven days' => [7, 7 * 1440, 'checked', 1],
    'a minute more' => [7, 7 * 1440 + 1, 'too_old', 0],
    'no limit' => [0, 400 * 1440, 'checked', 1],
]);

it('keeps a dangerous value of the log at home as not sent while those alerts are off, but not one of a report', function (): void {
    MessageFixtures::setting('alerts.wellness_values_alert', false);
    AlertFixtures::type($this->user, $this->person, AlertFixtures::value('glucose', '30'));
    expect(($this->row)())->toBe(['is_critical' => true, 'danger_check' => 'not_sent'])->and(CriticalAlert::query()->count())->toBe(0);

    $paper = VaultFixtures::item($this->person);
    app()->forgetScopedInstances();
    [$saved] = app(RecordObservations::class)->handle($this->user, $this->person->id, ValueSource::Report, [AlertFixtures::value('potassium', '7')], $paper->id);
    expect($saved->alert)->not->toBeNull()->and($saved->value->danger_check)->toBe('checked');
});

it('has words for every answer that leaves something open', function (string $locale): void {
    app()->setLocale($locale);
    foreach (DangerAnswer::cases() as $answer) {
        $words = $answer->words('01/01/2027');
        in_array($answer, [DangerAnswer::Checked, DangerAnswer::NoLimits], true)
            ? expect($words)->toBeNull()
            : expect($words)->toBeString()->not->toContain('vault_values', '{');
    }
})->with(['bn', 'en']);
