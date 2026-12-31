<?php

declare(strict_types=1);

use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Payments\Actions\Approvals\DecideSettingValue;
use App\Modules\Payments\Models\MoneyApproval;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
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

it('compares with a longer time that is saved for a later day too, so nothing goes around it', function (): void {
    w25p_set($this->ann, W25_KEEP, 9, '2027-02-01 00:00:00');

    expect(fn () => w25p_set($this->ann, W25_KEEP, 6, '2027-03-01 00:00:00'))->toThrow(InvalidSettingValue::class, 'takes effect now only')
        ->and(fn () => w25p_set($this->ann, W25_KEEP, 6))->toThrow(InvalidSettingValue::class, 'a second person must agree');
});

it('is never saved for a later day when it is shorter', function (): void {
    expect(fn () => w25p_set($this->ann, W25_KEEP, 2, '2027-02-01 00:00:00'))->toThrow(InvalidSettingValue::class, 'takes effect now only')
        ->and(MoneyApproval::query()->count())->toBe(0);
});

it('is refused by the database too, by the open door and by a line written past the service', function (): void {
    expect(fn () => DB::transaction(fn () => w25p_as($this->ann)->agreedByTwo()->set(W25_KEEP, 2, SettingScope::global(), 'The lawyer told us so.')))
        ->toThrow(QueryException::class, 'needs the agreement of a second person in the same transaction');

    $line = fn (string $key, int $value, string $from = '2027-01-15 06:00+00'): Closure => fn () => DB::table('setting_changes')->insert(['key' => $key, 'scope_type' => 'global',
        'action' => 'set', 'new_value' => (string) $value, 'version' => 99, 'changed_by' => $this->ann->id, 'reason' => 'x', 'effective_from' => $from, 'changed_at' => '2027-01-15 06:00+00']);
    schemaRefuses($line(W25_KEEP, 4), 'second person');
    schemaRefuses($line(W25_KEEP, 4, '2027-02-01 06:00+00'), 'never from a later day');
    schemaRefuses($line('retention.brake_rows', 6000), 'second person');
    $line(W25_KEEP, 6)();
    $line('retention.brake_rows', 100)();
    expect(DB::table('setting_changes')->count())->toBe(2);
});

it('lets the system set a shorter time from the console, as the seeders and the tests do', function (): void {
    app(SettingsService::class)->asSystem()->set(W25_KEEP, 2, SettingScope::global(), 'Test');

    expect(w25p_value(W25_KEEP))->toBe(2);
});
