<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Reports\Ask;
use App\Core\Reports\Column;
use App\Core\Reports\Report;
use App\Core\Reports\Reports;
use App\Core\Reports\Sight;
use App\Core\Reports\Span;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Slot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Reports and what they speak of (plan-WP-24). */
final class ReportFixtures
{
    /** Reads our pages in English. */
    public static function english(User $user): User
    {
        DB::table('users')->where('id', $user->id)->update(['locale' => 'en']);

        return $user->refresh();
    }

    public static function report(string $key): Report
    {
        return app(Reports::class)->get($key) ?? throw new \LogicException("no report {$key}");
    }

    /**
     * What somebody gets for these days.
     *
     * @param  array<string, string>  $only
     */
    public static function ask(string $key, User $by, string $from, string $to, array $only = []): Ask
    {
        return new Ask($by, self::report($key)->sight($by) ?? throw new \LogicException("not for them: {$key}"), Span::days($from, $to), $only);
    }

    /**
     * @param  array<string, string>  $only
     * @return array{rows: list<array<string, int|string|null>>, sums: array<string, int>}
     */
    public static function read(string $key, User $by, string $from, string $to, array $only = []): array
    {
        $ask = self::ask($key, $by, $from, $to, $only);

        return ['rows' => iterator_to_array(self::report($key)->rows($ask), false), 'sums' => self::report($key)->sums($ask)];
    }

    /**
     * Every sum of a report that shows rows is the sum of its rows, and every row holds the columns of the report and no other.
     *
     * @param  array{rows: list<array<string, int|string|null>>, sums: array<string, int>}  $read
     */
    public static function holds(string $key, array $read): void
    {
        $columns = self::report($key)->columns(Sight::Rows);
        $adds = array_column(array_filter($columns, static fn (Column $column): bool => $column->adds), 'key');
        foreach ($read['rows'] as $row) {
            expect(array_keys($row))->toBe(array_column($columns, 'key'));
        }

        expect($read['sums'])->toEqual(array_combine($adds, array_map(static fn (string $one): int => (int) array_sum(array_column($read['rows'], $one)), $adds)));
    }

    /**
     * Consults that were brought to an end: 60 seconds of waiting, 600 of talking. One doctor has them half an hour apart, the last one at $endedAt.
     *
     * @param  array<string, mixed>  $booking
     */
    public static function done(int $many, string $endedAt, ?string $doctorId = null, array $booking = []): ?Consult
    {
        $last = null;
        for ($i = 0; $i < $many; $i++) {
            $ended = CarbonImmutable::parse($endedAt)->subSeconds($i * ($doctorId === null ? 1 : 1800));
            $slot = Slot::factory()->at($ended->subSeconds(660))->create($doctorId === null ? [] : ['doctor_id' => $doctorId]);
            $booked = Booking::factory()->create(['slot_id' => $slot->id, 'status' => 'completed', ...$booking]);
            $last = Consult::factory()->closed()->create(['booking_id' => $booked->id, 'mode' => $booked->mode, 'started_at' => $ended->subSeconds(600), 'ended_at' => $ended,
                'closed_at' => $ended->addMinute(), 'close_kind' => 'no_prescription']);
        }

        return $last;
    }
}
