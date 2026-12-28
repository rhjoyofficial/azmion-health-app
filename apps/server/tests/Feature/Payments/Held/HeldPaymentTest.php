<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Actions\Checkout\SettlePayment;
use App\Modules\Payments\Contracts\BankState;
use App\Modules\Payments\Contracts\BankTry;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Jobs\RefuseOldHeldPaymentsJob;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Payment;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/*
 * A payment that is held (plan-WP-13 decision 15). Risky: finance releases or refuses it, and after 24 hours the clock refuses. Another
 * amount or currency than ours: no clock and no release, whatever anybody presses.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->ann, $this->ben] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Ben Office')];
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
    $this->risky = function (int $feeTaka = 500, ?Booking $booking = null): Payment {
        $booking ??= $this->booking;
        DB::table('bookings')->where('id', $booking->id)->update(['fee_taka' => $feeTaka]);
        $id = (string) Pay::start($this->user, $booking->id, shown: $feeTaka)->paymentId;
        Pay::press($id, PracticeButton::Risky);

        return Pay::check($id);
    };
    /** The bank confirms this much of our 500 taka. */
    $this->wrong = function (int $paisa, string $currency = 'BDT'): Payment {
        $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
        app(SettlePayment::class)->handle($id, [new BankTry(BankState::Valid, 'B-1', 'V-1', $paisa, $currency)]);

        return Payment::query()->findOrFail($id);
    };
    /** @return bool done; false: it waits for a second person */
    $this->do = function (string $what, Payment $payment, ?User $by = null): bool {
        app()->forgetScopedInstances();
        $done = app(DecideHeldPayment::class)->{$what}($by ?? $this->ann, $payment->id, 'The bank said it is fine.');
        Pay::commitChecks();

        return $done;
    };
    $this->answer = function (bool $agrees, ?User $by = null): void {
        app()->forgetScopedInstances();
        app(DecideApproval::class)->handle($by ?? $this->ben, MoneyApproval::query()->orderByDesc('id')->firstOrFail()->id, $agrees);
        Pay::commitChecks();
    };
    $this->night = function (): void {
        app()->forgetScopedInstances();
        app()->call([new RefuseOldHeldPaymentsJob, 'handle']);
        Pay::commitChecks();
    };
    $this->word = fn (Closure $do): string => Pay::problem($do)->problem;
});

it('released: it counts as paid, and the consult is given', function (): void {
    $payment = ($this->risky)();
    expect($payment->status)->toBe('on_hold')->and(($this->do)('release', $payment))->toBeTrue()
        ->and($payment->refresh()->status)->toBe('paid')->and($this->booking->refresh()->status)->toBe('confirmed')
        ->and(Pay::balances())->toBe([1100 => 500, 2100 => 400, 4110 => 100]);
});

it('released after the time is gone: all the money goes back', function (): void {
    $payment = ($this->risky)();
    Pay::runOut($this->clock, $this->booking);
    $this->clock->set('2027-01-17 10:00:00');
    ($this->do)('release', $payment);
    expect($payment->refresh()->status)->toBe('paid')->and($payment->unused_reason)->not->toBeNull()->and(Pay::balances())->toBe([1100 => 500, 2210 => 500]);
});

it('refused: all the money goes back, and nothing is given', function (): void {
    $payment = ($this->risky)();
    expect(($this->do)('refuse', $payment))->toBeTrue()->and(Pay::refunds())->toBe([['held_refused', 'approved', 500, 0, 500]])->and($this->booking->refresh()->status)->toBe('pending_payment')
        ->and($payment->refresh()->hold_note)->toBe('The bank said it is fine.')->and(DB::table('audit_logs')->where('action', 'payment.refuse_decided')->sole()->reason)->toBeNull();
});

it('is decided once: whoever comes later is told', function (string $first, string $second): void {
    $payment = ($this->risky)();
    ($this->do)($first, $payment);
    expect(($this->word)(fn () => ($this->do)($second, $payment, $this->ben)))->toBe('nothing_waits')->and($payment->refresh()->status)->toBe('paid');
})->with([['release', 'refuse'], ['refuse', 'release'], ['release', 'release'], ['refuse', 'refuse']]);

it('released above the sum of one person only by two, and never by the one who asked', function (): void {
    $payment = ($this->risky)(2001);
    expect(($this->do)('release', $payment))->toBeFalse()->and($payment->refresh()->status)->toBe('on_hold')
        ->and(($this->word)(fn () => ($this->answer)(true, $this->ann)))->toBe('second_person_same')->and(($this->word)(fn () => ($this->do)('release', $payment, $this->ben)))->toBe('waits_already');
    ($this->answer)(true);
    expect($payment->refresh()->status)->toBe('paid')->and($this->booking->refresh()->status)->toBe('confirmed');
});

it('released by one at the sum itself, and refused by one whatever the sum', function (): void {
    expect(($this->do)('release', ($this->risky)(2000)))->toBeTrue();
    $more = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
    expect(($this->do)('refuse', ($this->risky)(5000, $more)))->toBeTrue();
});

it('is held on when the second person says no, and a no of anybody ends what waits', function (): void {
    $payment = ($this->risky)(3000);
    ($this->do)('release', $payment);
    ($this->answer)(false);
    expect($payment->refresh()->status)->toBe('on_hold');
    ($this->do)('release', $payment);
    ($this->do)('refuse', $payment, $this->ben);
    expect(MoneyApproval::query()->orderByDesc('id')->firstOrFail()->status)->toBe('expired')->and(Pay::refunds())->toBe([['held_refused', 'approved', 3000, 0, 3000]]);
});

it('of another amount or currency is never released, by nobody and by no clock', function (int $paisa, string $currency): void {
    $payment = ($this->wrong)($paisa, $currency);
    expect(($this->word)(fn () => ($this->do)('release', $payment)))->toBe('not_released');
    $this->clock->advance('100 days');
    ($this->night)();
    expect($payment->refresh()->status)->toBe('on_hold')->and($this->booking->refresh()->status)->not->toBe('confirmed');
})->with(['one taka less' => [49900, 'BDT'], 'fifty paisa more' => [50050, 'BDT'], 'dollars' => [50000, 'USD']]);

it('of a wrong amount in whole taka is refused by one, and what came goes back, never the price', function (): void {
    expect(($this->do)('refuse', ($this->wrong)(49900)))->toBeTrue()->and(Pay::refunds())->toBe([['held_refused', 'approved', 499, 0, 499]])
        ->and(MoneyDifference::query()->sole()->only(['status', 'solved_by', 'note']))->toBe(['status' => 'solved', 'solved_by' => $this->ann->id, 'note' => 'The bank said it is fine.']);
});

it('of paisa or another currency is refused by two: the rest is given back by hand in the panel of the bank', function (int $paisa, string $currency, string $status, array $refunds): void {
    $payment = ($this->wrong)($paisa, $currency);
    expect(($this->do)('refuse', $payment))->toBeFalse()->and($payment->refresh()->status)->toBe('on_hold')->and(MoneyDifference::query()->sole()->status)->toBe('open');
    ($this->answer)(true);
    expect($payment->refresh()->status)->toBe($status)->and(Pay::refunds())->toBe($refunds)
        ->and(MoneyDifference::query()->sole()->only(['status', 'solved_by', 'note']))->toBe(['status' => 'solved', 'solved_by' => $this->ben->id, 'note' => 'The bank said it is fine.']);
})->with([
    'fifty paisa more' => [50050, 'BDT', 'paid', [['held_refused', 'approved', 500, 0, 500]]],
    'fifty paisa in all' => [50, 'BDT', 'closed', []],
    'dollars' => [50000, 'USD', 'closed', []],
]);

it('is refused by the clock after 24 hours, and not a minute before', function (): void {
    $payment = ($this->risky)(3000);
    ($this->do)('release', $payment);
    $this->clock->advance('23 hours 59 minutes');
    ($this->night)();
    expect($payment->refresh()->status)->toBe('on_hold');
    $this->clock->advance('1 minute');
    ($this->night)();
    expect(Pay::refunds())->toBe([['held_refused', 'approved', 3000, 0, 3000]])->and(MoneyApproval::query()->sole()->status)->toBe('expired')
        ->and(($this->word)(fn () => ($this->answer)(true)))->toBe('nothing_waits');
    ($this->night)();
    expect(Pay::refunds())->toHaveCount(1);
});

it('counts the hours from the moment it was held, not from the tap', function (): void {
    $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
    $this->clock->advance('20 hours');
    Pay::press($id, PracticeButton::Risky);
    Pay::check($id);
    $this->clock->advance('23 hours');
    ($this->night)();
    expect(Payment::query()->findOrFail($id)->status)->toBe('on_hold');
});

// The job picks the old ones, and the row may have changed or the setting been raised since: the action looks again under its lock.
it('is refused by the clock only when its own hours are over, whoever picked it', function (): void {
    $payment = ($this->risky)();
    $this->clock->advance('23 hours 59 minutes');
    app(DecideHeldPayment::class)->refuseByClock($payment->id);
    expect($payment->refresh()->status)->toBe('on_hold')->and(Pay::refunds())->toBe([]);
    $this->clock->advance('1 minute');
    app(DecideHeldPayment::class)->refuseByClock($payment->id);
    expect($payment->refresh()->status)->toBe('paid')->and(Pay::refunds())->toHaveCount(1);
});

it('goes on with the next one when one cannot be refused', function (): void {
    Exceptions::fake();
    $first = ($this->risky)();
    $second = ($this->risky)(500, Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00')));
    DB::table('payments')->where('id', $first->id)->update(['journal_entry_id' => null]);
    $this->clock->advance('24 hours');
    ($this->night)();
    expect([$first->refresh()->status, $second->refresh()->status])->toBe(['on_hold', 'paid']);
    Exceptions::assertReportedCount(1);
});

it('is not decided by the side of the payer, nor without the right', function (string $what): void {
    $payment = ($this->risky)();
    Pay::samePhone($this->ann, BookingFixtures::caregiver($this->person, ['bookings']));
    expect(($this->word)(fn () => ($this->do)($what, $payment)))->toBe('own_money')
        ->and(fn () => ($this->do)($what, $payment, OfficeFixtures::office(['OPS'], 'Cem Office')))->toThrow(AuthorizationException::class)->and($payment->refresh()->status)->toBe('on_hold');
})->with(['release', 'refuse']);
