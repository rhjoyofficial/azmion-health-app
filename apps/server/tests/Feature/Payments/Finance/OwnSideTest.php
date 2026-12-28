<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Support\OwnSide;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/* The lists of finance hide the buttons for money of the reader's own side. The rule is TwoPeople::isOwn(); the list says the same with a few questions. */

beforeEach(function (): void {
    Pay::boot();
    $this->staff = OfficeFixtures::office(['FIN'], 'Ann Office');
    [$this->user, $this->person] = BookingFixtures::signedUp();
    [$this->stranger, $this->strangersRecord] = BookingFixtures::signedUp();
});

it('says what the rule says, for every way to be on the side of the money', function (string $case, bool $isOwn): void {
    $row = [$this->user->id, $this->person->id];
    match ($case) {
        'a stranger' => null,
        'the payer' => $row[0] = $this->staff->id,
        'the phone of the payer' => Pay::samePhone($this->staff, $this->user),
        'the phone of a caregiver' => Pay::samePhone($this->staff, BookingFixtures::caregiver($this->person, ['bookings'])),
        'the phone of the parent of the patient' => (function () use (&$row): void {
            $row = [$this->stranger->id, BookingFixtures::child($this->person)->id];
            Pay::samePhone($this->staff, $this->user);
        })(),
        'the phone of the parent, and the child is no patient here' => (function () use (&$row): void {
            BookingFixtures::child($this->person);
            $row = [$this->user->id, null];
            Pay::samePhone($this->staff, $this->user);
        })(),
        'the phone of the patient whom another one paid for' => (function () use (&$row): void {
            $row = [$this->stranger->id, $this->person->id];
            Pay::samePhone($this->staff, $this->user);
        })(),
        default => throw new LogicException($case),
    };
    app()->forgetScopedInstances();
    $staff = User::query()->findOrFail($this->staff->id);
    $list = app(OwnSide::class)->of($staff, [$row, [$this->stranger->id, $this->strangersRecord->id]]);
    expect($list[OwnSide::key(...$row)])->toBe($isOwn)->and(app(TwoPeople::class)->isOwn($staff, ...$row))->toBe($isOwn)
        ->and($list[OwnSide::key($this->stranger->id, $this->strangersRecord->id)])->toBeFalse();
})->with([
    ['a stranger', false], ['the payer', true], ['the phone of the payer', true], ['the phone of a caregiver', true], ['the phone of the parent of the patient', true],
    ['the phone of the parent, and the child is no patient here', true], ['the phone of the patient whom another one paid for', true],
]);

it('asks as often for twenty rows as for two', function (): void {
    $rows = [];
    foreach (range(1, 20) as $_) {
        [$payer, $record] = BookingFixtures::signedUp();
        $rows[] = [$payer->id, $record->id];
    }
    $questions = function (array $rows): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(OwnSide::class)->of($this->staff, $rows);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    expect($questions($rows))->toBe($questions(array_slice($rows, 0, 2)))->toBeLessThan(5);
});

it('asks nothing for an empty list', function (): void {
    expect(app(OwnSide::class)->of($this->staff, []))->toBe([]);
});
