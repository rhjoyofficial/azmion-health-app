<?php

declare(strict_types=1);

use App\Core\Reports\Number;
use App\Core\Reports\Part;
use App\Core\Reports\Slice;
use App\Core\Reports\Span;
use App\Core\Reports\Unit;
use App\Modules\Payments\Contracts\MoneyFigures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PayFixtures;

/* The money of the tiles: every one of them is a number of MoneyFigures, never a sum of its own (plan-WP-24 decision 3). */

/** @return array<string, Number> */
function wp24a_money(): array
{
    return collect(app()->tagged(Number::TAG))->filter(static fn (Number $one): bool => str_starts_with($one->key(), 'money_'))
        ->keyBy(static fn (Number $one): string => $one->key())->all();
}

it('gives each sum of the books under a name of its own', function (): void {
    expect(array_keys(wp24a_money()))->toBe(['money_paid', 'money_back', 'money_owed', 'money_doctors', 'money_partners', 'money_ours', 'money_fees', 'money_paid_out'])
        ->and(array_unique(array_map(static fn (Number $one): Unit => $one->unit(), array_values(wp24a_money())), SORT_REGULAR))->toBe([Unit::Taka]);
});

it('says the same as the reader of the books, for a time, for each day and for each field', function (): void {
    PayFixtures::boot();
    [$user, $person] = BookingFixtures::signedUp();
    $booking = PayFixtures::booked($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    PayFixtures::paid($user, $booking->id);
    $books = app(MoneyFigures::class);
    $day = '2027-01-15';
    $sums = $books->of(Span::day($day));
    $read = static fn (string $key, Part ...$by): array => array_map(static fn (Slice $one): array => [...array_values($one->parts), $one->value], wp24a_money()[$key]->of(Span::day($day), $by));

    expect($sums->paidTaka)->toBe(BookingFixtures::FEE)
        ->and($read('money_paid'))->toBe([[$sums->paidTaka]])
        ->and($read('money_doctors'))->toBe([[$sums->doctorsTaka]])
        ->and($read('money_ours', Part::Day))->toBe([[$day, $sums->oursTaka]])
        ->and($read('money_paid', Part::Day, Part::Field))->toBe([[$day, $booking->speciality_id, $sums->paidTaka]])
        ->and($read('money_paid', Part::Field))->toBe([[$booking->speciality_id, $sums->paidTaka]])
        ->and(fn () => wp24a_money()['money_paid']->of(Span::day($day), [Part::Doctor]))->toThrow(LogicException::class, 'doctor');
});
