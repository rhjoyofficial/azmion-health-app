<?php

declare(strict_types=1);

use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\NightRun;
use App\Modules\Payments\Support\NightCheck;
use App\Modules\Payments\Support\NightLine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;
use Tests\Support\SslCommerzFake as Bank;

/*
 * What the office reads about the night (plan-WP-13 decision 42): when it ran last, how long it took, how many were not asked; red when
 * a night is not done by the evening, or when none ran at all.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Str::createUuidsUsing(fn () => Uuid::uuid7($this->clock->now()));
    Bank::boot();
    $this->at = fn (string $dhaka) => $this->clock->set(CarbonImmutable::parse($dhaka, 'Asia/Dhaka'));
    $this->run = static fn (string $night, string $part, ?string $end, array $but = []): NightRun => NightRun::factory()->create(['night' => $night, 'part' => $part,
        'started_at' => CarbonImmutable::parse("{$night} 01:30", 'Asia/Dhaka')->utc(), 'finished_at' => $end === null ? null : CarbonImmutable::parse("{$night} {$end}", 'Asia/Dhaka')->utc(), ...$but]);
    $this->line = static function (): array {
        app()->forgetScopedInstances();

        return app(NightLine::class)->handle();
    };
});

afterEach(fn () => Str::createUuidsNormally());

it('says nothing false before the first night', function (): void {
    expect(($this->line)())->toBe(['night' => ['lastNight' => null, 'endedAt' => null, 'tookSeconds' => null, 'notAsked' => 0, 'isLimitReached' => false, 'isRed' => false, 'bankShut' => null], 'redDifferenceCount' => 0]);
});

it('says when the last night ended, how long it took and how many were not asked', function (): void {
    ($this->at)('2027-01-16 09:00');
    ($this->run)('2027-01-15', 'payments', '01:40', ['not_asked' => 9]);
    ($this->run)('2027-01-16', 'paid', '01:32', ['asked' => 40, 'not_asked' => 2]);
    ($this->run)('2027-01-16', 'payments', '01:35', ['asked' => 58, 'not_asked' => 1]);
    ($this->run)('2027-01-16', 'sums', '01:31');
    expect(($this->line)()['night'])->toBe(['lastNight' => '2027-01-16', 'endedAt' => '2027-01-15T19:35:00Z', 'tookSeconds' => 300, 'notAsked' => 3, 'isLimitReached' => false, 'isRed' => false, 'bankShut' => null]);
});

it('has no end while one part runs, and counts what still stands behind the place', function (): void {
    Bank::payment();
    Bank::payment();
    ($this->at)('2027-01-16 01:31');
    ($this->run)('2027-01-16', 'paid', '01:30');
    ($this->run)('2027-01-16', 'payments', null, ['not_asked' => 1]);
    expect(array_intersect_key(($this->line)()['night'], array_flip(['endedAt', 'tookSeconds', 'notAsked', 'isRed'])))->toBe(['endedAt' => null, 'tookSeconds' => null, 'notAsked' => 3, 'isRed' => false]);
});

it('says that the limit was reached', function (int $left, bool $isReached): void {
    Pay::set('payments.nightly_check_limit', 100);
    ($this->run)('2027-01-16', 'paid', '01:40', ['asked' => 70]);
    ($this->run)('2027-01-16', 'payments', '01:50', ['asked' => 30, 'not_asked' => $left]);
    expect(($this->line)()['night']['isLimitReached'])->toBe($isReached);
})->with([[0, false], [1, true]]);

it('turns red at six in the evening when the night is not done, stays so, and is green again when it is', function (string $part): void {
    Bank::payment();
    foreach (['paid', 'payments', 'sums'] as $one) {
        ($this->run)('2027-01-16', $one, $one === $part ? null : '01:40');
    }
    $isRed = function (string $at): bool {
        ($this->at)($at);

        return ($this->line)()['night']['isRed'];
    };
    expect($isRed('2027-01-16 17:59'))->toBeFalse()->and($isRed('2027-01-16 18:00'))->toBeTrue();
    // A newer night that is done does not make up for it: something stands still.
    foreach (['paid', 'payments', 'sums'] as $one) {
        ($this->run)('2027-01-17', $one, '01:40');
    }
    expect($isRed('2027-01-17 09:00'))->toBeTrue();
    DB::table('night_runs')->whereNull('finished_at')->update(['finished_at' => $this->clock->now()]);
    expect($isRed('2027-01-17 09:00'))->toBeFalse()->and($isRed('2027-01-18 17:59'))->toBeFalse();
})->with(['paid', 'payments', 'sums']);

it('turns red when no night has run at all, on the first evening after the first payment', function (): void {
    $isRed = function (string $at): bool {
        ($this->at)($at);

        return ($this->line)()['night']['isRed'];
    };
    expect($isRed('2027-01-15 20:00'))->toBeFalse();
    Bank::payment();
    expect($isRed('2027-01-15 21:00'))->toBeFalse()->and($isRed('2027-01-16 17:59'))->toBeFalse()->and($isRed('2027-01-16 18:00'))->toBeTrue()->and($isRed('2027-01-17 08:00'))->toBeTrue();
});

it('turns red when the nights stop', function (): void {
    ($this->run)('2027-01-15', 'payments', '01:40');
    ($this->at)('2027-01-16 17:59');
    expect(($this->line)()['night']['isRed'])->toBeFalse();
    ($this->at)('2027-01-16 18:00');
    expect(($this->line)()['night']['isRed'])->toBeTrue();
});

it('says in words why the bank is shut', function (Closure $shut, string $why): void {
    $shut();
    app()->setLocale('en');
    $en = ($this->line)()['night']['bankShut'];
    app()->setLocale('bn');
    $bn = ($this->line)()['night']['bankShut'];
    expect($en)->toContain($why)->not->toContain('money_office')->and($bn)->not->toContain('money_office')->not->toBe($en);
})->with([
    [static fn () => config(['payments.sslcommerz.store_id' => '']), 'not set up'],
    [static fn () => Pay::sampleModeOff(), 'sample mode is off'],
]);

it('does not speak of an account that is not in use', function (): void {
    config(['payments.gateway' => 'practice', 'payments.sslcommerz.store_id' => '']);
    expect(($this->line)()['night']['bankShut'])->toBeNull();
});

it('counts the differences that have been open for too long, by the setting', function (): void {
    ($this->at)('2027-01-16 12:00');
    foreach (['2027-01-14 11:59', '2027-01-14 12:01', '2027-01-10 09:00'] as $i => $found) {
        $at = CarbonImmutable::parse($found, 'Asia/Dhaka')->utc();
        MoneyDifference::factory()->create(['kind' => 'ours_only', 'payment_id' => Bank::payment()->id, 'found_at' => $at, 'last_seen_at' => $at, 'status' => $i === 2 ? 'gone' : 'open']);
    }
    expect(($this->line)()['redDifferenceCount'])->toBe(1);
    Pay::set('reconciliation.red_after_days', 1);
    expect(($this->line)()['redDifferenceCount'])->toBe(2);
});

it('makes the health answer red without a word about money', function (): void {
    expect(config()->array('health.checks'))->toContain(NightCheck::class)->and(app(NightCheck::class)->name())->toBe('money_night');
    app(NightCheck::class)->run();
    ($this->run)('2027-01-16', 'payments', null);
    ($this->at)('2027-01-16 18:00');
    expect(fn () => app(NightCheck::class)->run())->toThrow(RuntimeException::class);
});

it('stands on the first page of finance', function (): void {
    // What the page is given, without a build of the pages.
    $this->withoutVite();
    Back::signIn(OfficeFixtures::office(['FIN'], 'Ann Office'));
    $page = Back::page('/admin/money', 'admin/money/index');
    expect($page['night'])->toBe(($this->line)()['night'])->and($page['redDifferenceCount'])->toBe(0);
});
