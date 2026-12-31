<?php

declare(strict_types=1);

use App\Core\Reports\Number;
use App\Core\Reports\Span;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\NoShowRecord;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Support\Models\Complaint;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\SupportFixtures;

/*
 * The first page of the admin panel (AD-04, AD-05; plan-WP-24 decisions 4, 5 and 9): each role sees the numbers of its own work, the medical
 * lead no small ones, and the approver only months that are over.
 */

const WP24A_MONEY = ['money_paid', 'money_back', 'money_doctors', 'money_partners', 'money_ours'];

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    AccessFixtures::boot();
    Cache::flush();
});

/** @return array<string, mixed> */
function wp24a_home(User $staff): array
{
    return SupportFixtures::page($staff, '/admin')['work'];
}

/** @return array<string, array<string, mixed>> */
function wp24a_tiles(User $staff): array
{
    return array_column(wp24a_home($staff)['tiles'], null, 'key');
}

function wp24a_done(int $many, string $endedAt): void
{
    $ended = CarbonImmutable::parse($endedAt);
    for ($i = 0; $i < $many; $i++) {
        $booking = Booking::factory()->create(['slot_id' => Slot::factory()->at($ended->subMinutes(12))->create()->id, 'status' => 'completed']);
        Consult::factory()->closed()->create(['booking_id' => $booking->id, 'started_at' => $ended->subMinutes(10), 'ended_at' => $ended, 'closed_at' => $ended->addMinute()]);
    }
}

it('shows each role the numbers of its own work', function (array $roles, array $keys, string $span): void {
    $work = wp24a_home(AccessFixtures::staff($roles));

    expect(array_column($work['tiles'], 'key'))->toBe($keys)->and($work['span'])->toBe($span)->and($work['asOf'])->toBe('2027-01-15T06:00:00Z');
})->with([
    'operations' => [['OPS'], ['consults_done', 'bookings_coming', 'wait_average', 'no_shows', 'bookings_cancelled', 'complaints_came'], 'day'],
    'finance' => [['FIN'], WP24A_MONEY, 'day'],
    'the medical lead' => [['ML'], ['consults_done', 'wait_average', 'complaints_came'], 'day'],
    'an administrator' => [['ADM'], ['consults_done', 'bookings_coming', 'wait_average', 'no_shows', 'bookings_cancelled', 'complaints_came', ...WP24A_MONEY], 'day'],
    'the approver' => [['APR'], ['consults_done', 'complaints_came', ...WP24A_MONEY], 'month'],
    'two roles together' => [['ML', 'FIN'], ['consults_done', 'wait_average', 'complaints_came', ...WP24A_MONEY], 'day'],
    'who works with money sees its days, and only of the money' => [['APR', 'FIN'], WP24A_MONEY, 'day'],
]);

it('gives nothing to whoever may not see the dashboard', function (): void {
    expect(wp24a_home(AccessFixtures::staff(['CE'])))->tiles->toBe([]);
    DB::table('role_permissions')->whereNotIn('role_id', DB::table('roles')->select('id')->where('code', 'ADM'))->whereIn('permission_id', DB::table('permissions')->select('id')->where('key', 'admin.dashboard.read'))->delete();
    Cache::flush();
    app()->forgetScopedInstances();

    expect(wp24a_home(AccessFixtures::staff(['OPS'])))->tiles->toBe([]);
});

it('says today and the day before, the past from what the night has counted', function (): void {
    wp24a_done(2, '2027-01-15T05:00:00Z');
    DB::table('daily_metrics')->insert([['day' => '2027-01-14', 'metric' => 'consults_done', 'dimension' => '', 'value' => 9], ['day' => '2027-01-14', 'metric' => 'wait_seconds', 'dimension' => '', 'value' => 1080]]);
    $tiles = wp24a_tiles(AccessFixtures::staff(['OPS']));

    expect($tiles['consults_done'])->toMatchArray(['unit' => 'count', 'state' => 'shown', 'value' => 2, 'before' => 9])
        // 120 seconds each, the whole of it and not the mean of means.
        ->and($tiles['wait_average'])->toMatchArray(['unit' => 'seconds', 'state' => 'shown', 'value' => 120, 'before' => 120])
        // Nobody has counted it yet: that is no 0.
        ->and($tiles['no_shows'])->toMatchArray(['value' => 0, 'before' => null]);
});

it('has no wait to tell on a day without a consult', function (): void {
    expect(wp24a_tiles(AccessFixtures::staff(['OPS']))['wait_average'])->toMatchArray(['state' => 'empty', 'value' => null, 'before' => null]);
});

it('opens the list a number was counted from, for whoever may read that list', function (): void {
    expect(wp24a_tiles(AccessFixtures::staff(['OPS']))['bookings_coming']['url'])->toBe('/admin/bookings?filter[day]=2027-01-15&filter[status]=confirmed')
        ->and(wp24a_tiles(AccessFixtures::staff(['ADM']))['bookings_coming']['url'])->toBeNull();
});

it('opens the report a number stands in, for the same day and only for whoever sees all of it', function (): void {
    $urls = static fn (string $role): array => array_filter(array_column(wp24a_home(AccessFixtures::staff([$role]))['tiles'], 'url', 'key'));
    [$consults, $money] = ['/admin/reports/consults?from=2027-01-15&to=2027-01-15', '/admin/reports/money?from=2027-01-15&to=2027-01-15'];

    expect($urls('FIN'))->toBe(array_fill_keys(WP24A_MONEY, $money))
        ->and($urls('ADM'))->toBe([...array_fill_keys(['consults_done', 'wait_average', 'no_shows', 'bookings_cancelled'], $consults), ...array_fill_keys(WP24A_MONEY, $money)])
        ->and($urls('ML'))->toBe([]);
    foreach ([$consults => 'done', $money => 'paid'] as $url => $column) {
        expect(SupportFixtures::page(AccessFixtures::staff(['ADM']), $url)['sums'])->toHaveKey($column);
    }
});

it('hides a small number from the medical lead, and what belongs to it', function (int $many, string $state, ?int $value): void {
    wp24a_done($many, '2027-01-15T05:00:00Z');
    DB::table('daily_metrics')->insert([['day' => '2027-01-14', 'metric' => 'consults_done', 'dimension' => '', 'value' => 4], ['day' => '2027-01-14', 'metric' => 'wait_seconds', 'dimension' => '', 'value' => 480]]);
    $tiles = wp24a_tiles(AccessFixtures::staff(['ML']));

    expect($tiles['consults_done'])->toMatchArray(['state' => $state, 'value' => $value, 'before' => null])
        ->and($tiles['wait_average'])->toMatchArray(['state' => $state, 'value' => $value === null ? null : 120, 'before' => null])
        ->and(wp24a_tiles(AccessFixtures::staff(['OPS']))['consults_done'])->toMatchArray(['state' => 'shown', 'value' => $many, 'before' => 4]);
})->with([[4, 'small', null], [5, 'shown', 5]]);

it('shows the approver the last month that is over and the one before, never a day, and no way to a list', function (): void {
    Complaint::factory()->count(6)->create(['created_at' => '2026-12-31T17:59:00Z']);
    Complaint::factory()->count(5)->create(['created_at' => '2026-11-30T17:59:00Z']);
    Complaint::factory()->count(7)->create(['created_at' => '2027-01-02T06:00:00Z']);
    $work = wp24a_home(AccessFixtures::staff(['APR']));
    $tiles = array_column($work['tiles'], null, 'key');

    expect($work['month'])->toBe('2026-12')
        ->and($tiles['complaints_came'])->toMatchArray(['state' => 'shown', 'value' => 6, 'before' => 5, 'url' => null])
        ->and(array_filter(array_column($work['tiles'], 'url')))->toBe([])->and($work['desk'])->toBe([]);
});

it('hides the money of a month with only a few consults from the approver', function (): void {
    wp24a_done(3, '2026-12-10T05:00:00Z');
    $tiles = wp24a_tiles(AccessFixtures::staff(['APR']));

    foreach (['consults_done', ...WP24A_MONEY] as $key) {
        expect($tiles[$key])->toMatchArray(['state' => 'small', 'value' => null]);
    }
});

it('hides the sum of a month that its report hides: five subjects with one each would tell all five', function (): void {
    foreach (['technical', 'payment', 'refund', 'privacy', 'other'] as $topic) {
        Complaint::factory()->create(['created_at' => '2026-12-10T05:00:00Z', 'category' => $topic]);
    }

    expect(wp24a_tiles(AccessFixtures::staff(['APR']))['complaints_came'])->toMatchArray(['state' => 'small', 'value' => null]);
});

it('leaves the tile that cannot be read and shows the rest', function (): void {
    DB::statement('ALTER TABLE no_show_records RENAME TO no_show_records_gone');
    $tiles = wp24a_tiles(AccessFixtures::staff(['OPS']));

    expect($tiles['no_shows'])->toMatchArray(['state' => 'unread', 'value' => null])->and($tiles['consults_done'])->toMatchArray(['state' => 'shown', 'value' => 0]);
});

it('asks the tables once a minute and not for each person', function (): void {
    wp24a_tiles(AccessFixtures::staff(['OPS']));
    NoShowRecord::factory()->create(['party' => 'patient', 'detected_at' => '2027-01-15T05:30:00Z']);
    $same = wp24a_tiles(AccessFixtures::staff(['ADM']))['no_shows']['value'];
    TestClock::install('2027-01-15 06:01:01');

    expect([$same, wp24a_tiles(AccessFixtures::staff(['OPS']))['no_shows']['value']])->toBe([0, 1]);
});

it('offers the button "count again" to an administrator alone', function (): void {
    expect(wp24a_home(AccessFixtures::staff(['ADM']))['againUrl'])->toBe('/admin/metrics')->and(wp24a_home(AccessFixtures::staff(['OPS']))['againUrl'])->toBeNull();
});

it('has words for the name and the meaning of every number, in both languages', function (): void {
    foreach (['bn', 'en'] as $locale) {
        $words = json_decode((string) file_get_contents(lang_path("json/staff_home/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
        foreach ([...array_map(static fn (Number $one): string => $one->key(), [...app()->tagged(Number::TAG)]), 'wait_average'] as $key) {
            expect($words)->toHaveKeys(["staff_home.number.{$key}.name", "staff_home.number.{$key}.what"]);
        }
    }
    expect(Span::day('2027-01-15')->length())->toBe(1);
});
