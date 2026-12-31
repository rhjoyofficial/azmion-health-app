<?php

declare(strict_types=1);

use App\Core\Reports\Part;
use App\Core\Reports\RowTally;
use App\Core\Reports\Slice;
use App\Core\Reports\Span;
use Illuminate\Support\Facades\DB;

/* The one way a number is counted from rows (plan-WP-24 decisions 1 and 2), so that a tile, a report and the nightly count agree. */

beforeEach(function (): void {
    DB::statement('CREATE TEMPORARY TABLE wp24a_things (at timestamptz(6) NOT NULL, field text NULL, mode text NOT NULL, seconds integer NOT NULL) ON COMMIT DROP');
    // The last second of 14 January in Dhaka, the first of the 15th, its last one, and the first of the 16th.
    foreach ([['2027-01-14 17:59:59.999999+00', 'skin', 'video', 10], ['2027-01-14 18:00:00+00', 'skin', 'audio', 20], ['2027-01-15 17:59:59.5+00', 'eye', 'video', 30],
        ['2027-01-15 12:00:00+00', null, 'video', 40], ['2027-01-15 18:00:00+00', 'eye', 'video', 50]] as [$at, $field, $mode, $seconds]) {
        DB::insert('INSERT INTO wp24a_things VALUES (?, ?, ?, ?)', [$at, $field, $mode, $seconds]);
    }
    $this->tally = new RowTally(DB::table('wp24a_things'), 'wp24a_things.at', [Part::Field->value => 'wp24a_things.field', Part::Mode->value => 'wp24a_things.mode']);
    $this->said = fn (array $slices): array => array_map(static fn (Slice $one): array => [...array_values($one->parts), $one->value], $slices);
});

it('counts a day of Dhaka and nothing of the day beside it', function (): void {
    expect(($this->said)($this->tally->of(Span::day('2027-01-15'))))->toBe([[3]])
        ->and(($this->said)($this->tally->of(Span::days('2027-01-14', '2027-01-16'), [Part::Day])))->toBe([['2027-01-14', 1], ['2027-01-15', 3], ['2027-01-16', 1]])
        ->and(($this->said)($this->tally->of(Span::days('2027-01-14', '2027-01-16'), [Part::Month])))->toBe([['2027-01', 5]]);
});

it('divides by its parts, in a fixed order, and says when a thing has none', function (): void {
    expect(($this->said)($this->tally->of(Span::day('2027-01-15'), [Part::Field, Part::Mode])))->toBe([['eye', 'video', 1], ['skin', 'audio', 1], [null, 'video', 1]]);
});

it('takes only what was asked for', function (): void {
    expect(($this->said)($this->tally->of(Span::day('2027-01-15'), [Part::Mode], [Part::Field->value => 'skin'])))->toBe([['audio', 1]])
        ->and($this->tally->of(Span::day('2027-03-01'), [Part::Mode]))->toBe([])
        // Without a part there is always one answer: nothing is 0.
        ->and(($this->said)($this->tally->of(Span::day('2027-03-01'))))->toBe([[0]]);
});

it('adds a column up where the number is a sum', function (): void {
    $sum = new RowTally(DB::table('wp24a_things'), 'wp24a_things.at', [], 'wp24a_things.seconds');

    expect(($this->said)($sum->of(Span::day('2027-01-15'))))->toBe([[90]]);
});

it('refuses a part that the number does not know, instead of leaving it out', function (): void {
    expect(fn () => $this->tally->of(Span::day('2027-01-15'), [Part::Doctor]))->toThrow(LogicException::class, 'doctor')
        ->and(fn () => $this->tally->of(Span::day('2027-01-15'), [], [Part::Doctor->value => 'x']))->toThrow(LogicException::class, 'doctor');
});
