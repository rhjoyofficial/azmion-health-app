<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Core\Health\Checks\TablePartsCheck;
use App\Core\Time\TestClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SmallAccount;

/*
 * Finding 54: on a server only the owner can make the months of the large tables, by hand with a release. Without its month nothing can be
 * written into the audit log, so somebody has to hear of it months before.
 */

beforeEach(function (): void {
    TestClock::install('2031-05-20 10:00:00');
    app(Partitions::class)->ensureAll(3);
});

function tableParts(): ?string
{
    return rescue(fn () => app(TablePartsCheck::class)->run(), fn (Throwable $e): string => $e->getMessage(), false);
}

it('is content while every large table has this month and the three after it', function (): void {
    expect(config()->array('core.partitions.tables'))->not->toBeEmpty()->and(tableParts())->toBeNull();
});

it('is red when one table is short of one month, and names both', function (string $table, string $month): void {
    Schema::drop("{$table}_{$month}");

    expect(tableParts())->toContain("{$table}_{$month}")
        ->and(array_filter(array_keys(config()->array('core.partitions.tables')), fn (string $one): bool => str_contains((string) tableParts(), $one)))->toHaveCount(1);
})->with([
    'the last one' => ['audit_logs', '2031_08'],
    'one in the middle' => ['message_logs', '2031_07'],
    'this very month' => ['notifications', '2031_05'],
]);

it('does not count a month that is no part of its table any more', function (): void {
    DB::statement('ALTER TABLE access_logs DETACH PARTITION access_logs_2031_08');

    expect(tableParts())->toContain('access_logs_2031_08');
});

it('names every table in the 300 letters that the page keeps', function (): void {
    TestClock::install('2040-01-15 06:00:00');

    foreach (array_keys(config()->array('core.partitions.tables')) as $table) {
        expect(mb_substr((string) tableParts(), 0, 300))->toContain("{$table}_2040_01");
    }
});

it('takes the number of months from the config', function (): void {
    config(['core.partitions.alarm_below' => 4]);
    expect(tableParts())->toContain('audit_logs_2031_09');

    config(['core.partitions.alarm_below' => 2]);
    Schema::drop('audit_logs_2031_08');
    expect(tableParts())->toBeNull();
});

it('works for the account of the app, which owns nothing', function (): void {
    SmallAccount::stepIn(SmallAccount::make());
    expect(tableParts())->toBeNull();

    TestClock::install('2031-06-01 00:00:00');
    expect(tableParts())->toContain('audit_logs_2031_09');
});

// The job runs at 01:00 in Dhaka on the first, which is still the last day of the month before in UTC.
it('stays content from one monthly run to the next where the app makes the months itself', function (): void {
    TestClock::install('2031-05-31 19:00:00');
    $this->artisan('core:partitions')->assertSuccessful();

    TestClock::install('2031-06-30 18:59:59');
    expect(tableParts())->toBeNull();
});
