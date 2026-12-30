<?php

declare(strict_types=1);

use App\Modules\Payments\Actions\Bank\SolveDifference;
use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Actions\Checkout\SettlePayment;
use App\Modules\Payments\Contracts\BankState;
use App\Modules\Payments\Contracts\BankTry;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Jobs\TellLateHeldMoneyJob;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\MoneyNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * Money of another sum or currency has no clock that sends it back (plan-WP-13 decision 15), so it waits for a person. After
 * `payments.held_hours` finance is told again, and the difference stands in the list as long as the money is held.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    $this->ann = OfficeFixtures::office(['FIN'], 'Ann Office');
    [$this->user, $person] = BookingFixtures::signedUp();
    $booking = Pay::booked($this->user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-20 09:00'));
    $this->wrong = function (int $paisa = 49900, string $currency = 'BDT') use ($booking): Payment {
        $id = (string) Pay::start($this->user, $booking->id)->paymentId;
        app(SettlePayment::class)->handle($id, [new BankTry(BankState::Valid, 'B-1', 'V-1', $paisa, $currency)]);

        return Payment::query()->findOrFail($id);
    };
    $this->risky = function () use ($booking): Payment {
        $id = (string) Pay::start($this->user, $booking->id)->paymentId;
        Pay::press($id, PracticeButton::Risky);

        return Pay::check($id);
    };
    $this->look = function (): void {
        app()->forgetScopedInstances();
        app()->call([new TellLateHeldMoneyJob, 'handle']);
        Pay::commitChecks();
    };
    /** How often finance was told that a payment waits: once when it came, and once more when it is late. */
    $this->told = fn (): int => count(array_keys(Back::told($this->ann), MoneyNotices::FOR_FINANCE_HELD, true));
});

it('is told once more after its hours, and not a minute before', function (int $paisa, string $currency): void {
    $payment = ($this->wrong)($paisa, $currency);
    $this->clock->advance('23 hours 59 minutes');
    ($this->look)();
    expect(($this->told)())->toBe(1);

    $this->clock->advance('1 minute');
    ($this->look)();
    $this->clock->advance('3 days');
    ($this->look)();
    expect(($this->told)())->toBe(2)->and(Back::differences())->toBe([['amount', 'open']])->and($payment->refresh()->status)->toBe('on_hold');
})->with(['one taka less' => [49900, 'BDT'], 'dollars' => [50000, 'USD']]);

it('comes back into the list when somebody closed the difference and the money is still held', function (): void {
    $payment = ($this->wrong)();
    $this->clock->advance('24 hours');
    ($this->look)();
    app(SolveDifference::class)->handle($this->ann, MoneyDifference::query()->sole()->id, 'I will look at it later.');
    $this->clock->advance('1 hour');
    ($this->look)();
    ($this->look)();

    expect(Back::differences())->toBe([['amount', 'solved'], ['amount', 'open']])->and(($this->told)())->toBe(3)
        ->and(MoneyDifference::query()->where('status', 'open')->sole()->only(['payment_id', 'expected_paisa', 'found_paisa']))
        ->toBe(['payment_id' => $payment->id, 'expected_paisa' => 50000, 'found_paisa' => 49900]);
});

it('says nothing about a risky one, which has its clock, nor about one that is decided', function (string $which): void {
    $payment = $which === 'risky' ? ($this->risky)() : ($this->wrong)();
    if ($which === 'decided') {
        app(DecideHeldPayment::class)->refuse($this->ann, $payment->id, 'The bank said it is fine.');
    }
    $before = Back::differences();
    $this->clock->advance('2 days');
    ($this->look)();

    expect(($this->told)())->toBe(1)->and(Back::differences())->toBe($before);
})->with(['risky', 'decided']);
