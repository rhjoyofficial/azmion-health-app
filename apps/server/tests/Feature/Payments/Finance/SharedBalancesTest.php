<?php

declare(strict_types=1);

use App\Core\Ledger\ChartOfAccounts;
use App\Core\Ledger\SharedBalances;
use App\Modules\Payments\Support\Postings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/* The first page of finance reads what we owe to patients. The reader opens accounts of nobody in particular only, holds no row and writes nothing. */

beforeEach(function (): void {
    Pay::boot();
    [$user, $person] = BookingFixtures::signedUp();
    Pay::wallet($user->id, 70);
    Pay::paid($user, Pay::booked($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'))->id);
});

it('says the balance of a shared account on its own side, and 0 before the first entry', function (): void {
    expect(app(SharedBalances::class)->of('1100-gateway-clearing'))->toBe(500)->and(app(SharedBalances::class)->of(Postings::OWED_BACK))->toBe(0);
});

it('never opens the account of a person', function (): void {
    $ofPeople = array_filter(ChartOfAccounts::codes(), static fn (string $code): bool => ChartOfAccounts::ownerType($code) !== null);
    expect($ofPeople)->toContain('2200-patient-wallet');
    foreach ($ofPeople as $code) {
        expect(fn () => app(SharedBalances::class)->of($code))->toThrow(InvalidArgumentException::class);
    }
    expect(fn () => app(SharedBalances::class)->of('9999-nothing'))->toThrow(InvalidArgumentException::class);
});

it('holds no row and writes nothing', function (): void {
    DB::flushQueryLog();
    DB::enableQueryLog();
    app(SharedBalances::class)->of(Postings::OWED_BACK);
    DB::disableQueryLog();
    $asked = array_column(DB::getQueryLog(), 'query');
    expect($asked)->not->toBe([]);
    foreach ($asked as $query) {
        expect($query)->toMatch('/^select /i')->not->toMatch('/ for (no key )?(update|share)/i');
    }
});
