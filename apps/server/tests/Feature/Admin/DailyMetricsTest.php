<?php

declare(strict_types=1);

use App\Core\Reports\Number;
use App\Core\Reports\Slice;
use App\Core\Reports\Span;
use App\Core\Reports\Unit;
use App\Modules\Admin\Jobs\DailyMetricsJob;
use App\Modules\Admin\Metrics\DailyMetrics;
use App\Modules\Booking\Models\NoShowRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\SupportFixtures;

/* Every night the numbers of the last three days anew (plan-WP-24 decision 4). The numbers of the videos stand in the same table and are not ours. */

beforeEach(fn () => AccessFixtures::boot('2027-01-15 19:30:00'));

/** @return array<string, int> */
function wp24a_day(string $day): array
{
    return DB::table('daily_metrics')->where('day', $day)->orderBy('metric')->pluck('value', 'metric')->map(static fn (mixed $value): int => (int) $value)->all();
}

it('writes every kept number of the last three days that are over, also a 0, so a day that was not counted can be told', function (): void {
    NoShowRecord::factory()->create(['party' => 'patient', 'detected_at' => '2027-01-15T10:00:00Z']);
    // The job runs at 01:30 of the 16th in Dhaka.
    app()->call([new DailyMetricsJob, 'handle']);
    $kept = collect(app()->tagged(Number::TAG))->filter(static fn (Number $one): bool => $one->isKept())->map->key()->sort()->values()->all();

    expect(DB::table('daily_metrics')->distinct()->orderBy('day')->pluck('day')->all())->toBe(['2027-01-13', '2027-01-14', '2027-01-15'])
        ->and(array_keys(wp24a_day('2027-01-15')))->toBe($kept)
        ->and($kept)->toContain('consults_done', 'complaints_came', 'money_paid')->not->toContain('bookings_coming')
        ->and(array_filter(wp24a_day('2027-01-15')))->toBe(['no_shows' => 1])
        ->and(array_filter(wp24a_day('2027-01-14')))->toBe([]);
});

it('says the same however often it runs, follows what changed since, and leaves the numbers of the videos', function (): void {
    DB::table('daily_metrics')->insert([
        ['day' => '2027-01-15', 'metric' => 'video_plays', 'dimension' => 'a video', 'value' => 7],
        ['day' => '2027-01-15', 'metric' => 'no_shows', 'dimension' => '', 'value' => 40],
    ]);
    $missed = NoShowRecord::factory()->count(2)->create(['party' => 'patient', 'detected_at' => '2027-01-15T10:00:00Z']);
    $metrics = app(DailyMetrics::class);
    $metrics->store('2027-01-15');
    $metrics->store('2027-01-15');
    $first = wp24a_day('2027-01-15');
    DB::table('no_show_records')->where('id', $missed[0]->id)->delete();
    $metrics->store('2027-01-15');

    expect([$first['no_shows'], $first['video_plays'], wp24a_day('2027-01-15')['no_shows'], wp24a_day('2027-01-15')['video_plays']])->toBe([2, 7, 1, 7]);
});

it('keeps the other numbers of a day when one cannot be read, and says so', function (): void {
    app()->bind('wp24a.broken', static fn (): Number => new class implements Number
    {
        public function key(): string
        {
            return 'broken_one';
        }

        public function unit(): Unit
        {
            return Unit::Count;
        }

        public function isKept(): bool
        {
            return true;
        }

        /** @return list<Slice> */
        public function of(Span $span, array $by = [], array $only = []): array
        {
            DB::select('SELECT * FROM no_such_table');

            return [];
        }
    });
    app()->tag('wp24a.broken', Number::TAG);

    expect(fn () => app(DailyMetrics::class)->store('2027-01-15'))->toThrow(RuntimeException::class, 'broken_one')
        ->and(wp24a_day('2027-01-15'))->toHaveKey('consults_done')->not->toHaveKey('broken_one');
});

function wp24a_again(string $role, string $day): TestResponse
{
    return SupportFixtures::post(AccessFixtures::staff([$role]), "/admin/metrics/{$day}/again");
}

it('lets an administrator, and nobody else, have a day counted again, and writes it down', function (): void {
    NoShowRecord::factory()->create(['party' => 'patient', 'detected_at' => '2026-12-24T10:00:00Z']);
    foreach (['OPS', 'FIN', 'ML', 'APR'] as $role) {
        wp24a_again($role, '2026-12-24')->assertForbidden();
    }
    expect(wp24a_day('2026-12-24'))->toBe([]);

    wp24a_again('ADM', '2026-12-24')->assertRedirect('/admin');

    expect(wp24a_day('2026-12-24')['no_shows'])->toBe(1)->and(AccessFixtures::audits('metrics.counted_again'))->toHaveCount(1);
});

it('counts no day that is not over or long gone, and none that is no day', function (): void {
    foreach (['2027-01-16', '2027-02-01', '2019-12-31'] as $day) {
        wp24a_again('ADM', $day)->assertRedirect()->assertSessionHasErrors('day');
    }
    foreach (['2026-02-30', 'yesterday'] as $day) {
        wp24a_again('ADM', $day)->assertNotFound();
    }

    expect(DB::table('daily_metrics')->count())->toBe(0);
});
