<?php

declare(strict_types=1);

use App\Core\Desk\DeskCount;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AccessFixtures;

/*
 * One line of the work desk (plan-WP-24 decision 5): how many wait, since when the oldest, how many are late. One question, and never a
 * count over more than a thousand rows.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    AccessFixtures::boot();
    DB::statement('CREATE TEMP TABLE desk_things (id int, asked_at timestamptz, due_at timestamptz) ON COMMIT DROP');
});

function wp24a_things(string ...$at): void
{
    foreach ($at as $i => $time) {
        DB::table('desk_things')->insert(['id' => $i, 'asked_at' => $time, 'due_at' => $time]);
    }
}

it('says how many wait, since when, and how many of them longer than the setting allows', function (): void {
    wp24a_things('2027-01-15 05:00:00+00', '2027-01-14 05:59:59+00', '2027-01-14 06:00:00+00', '2027-01-10 06:00:00+00');

    $line = app(DeskCount::class)->since(DB::table('desk_things'), 'asked_at', '/admin/things');

    expect([$line->count, $line->hasMore, $line->since->toIso8601ZuluString(), $line->isDue, $line->late, $line->url])
        ->toBe([4, false, '2027-01-10T06:00:00Z', false, 2, '/admin/things']);
});

it('is late by the date a thing has of its own', function (): void {
    wp24a_things('2027-01-15 05:59:59+00', '2027-01-15 06:00:00+00', '2027-02-01 00:00:00+00');

    $line = app(DeskCount::class)->due(DB::table('desk_things'), 'due_at', null);

    expect([$line->count, $line->since->toIso8601ZuluString(), $line->isDue, $line->late, $line->url])->toBe([3, '2027-01-15T05:59:59Z', true, 1, null]);
});

it('says nothing when nothing waits', function (): void {
    expect(app(DeskCount::class)->since(DB::table('desk_things'), 'asked_at', null))->toBeNull();
});

it('stops at a thousand and says that there are more, the oldest first', function (): void {
    DB::statement("INSERT INTO desk_things SELECT n, '2027-01-15 05:00:00+00'::timestamptz - n * interval '1 minute' FROM generate_series(1, 1500) n");
    DB::enableQueryLog();

    $line = app(DeskCount::class)->since(DB::table('desk_things')->orderByDesc('id'), 'asked_at', null, 1);

    expect([$line->count, $line->hasMore, $line->since->toIso8601ZuluString(), $line->late])->toBe([1000, true, '2027-01-14T04:00:00Z', 1000])
        ->and(array_filter(DB::getQueryLog(), static fn (array $one): bool => str_contains($one['query'], 'desk_things')))->toHaveCount(1);
});

it('takes the hours from the settings', function (): void {
    wp24a_things('2027-01-14 06:00:00+00');
    expect(app(SettingsService::class)->int('desk.late_hours'))->toBe(24)
        ->and(app(DeskCount::class)->since(DB::table('desk_things'), 'asked_at', null, 23)->late)->toBe(1)
        ->and(app(DeskCount::class)->since(DB::table('desk_things'), 'asked_at', null)->late)->toBe(0)
        ->and(Schema::hasTable('desk_things'))->toBeTrue();
});
