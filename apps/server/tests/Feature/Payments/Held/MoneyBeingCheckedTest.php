<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Jobs\ReleaseUnpaidBookingsJob;
use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Actions\Checkout\SettlePayment;
use App\Modules\Payments\Contracts\BankState;
use App\Modules\Payments\Contracts\BankTry;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PaymentPagesContract;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * While the bank's "risky" is looked at (plan-WP-13 decision 15), its money may still buy the booking. So no page asks for it a second
 * time, the server starts no second payment, and every page says what happens and until when. Money of another amount or currency can
 * never buy it, so there the booking stays open for a payment.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $this->base = "/app/people/{$this->person->id}/bookings";
    /** The payment of this login, called risky by the bank at noon. */
    $this->risky = function (): Payment {
        $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
        Pay::press($id, PracticeButton::Risky);

        return Pay::check($id);
    };
    /** @return array<string, mixed> the props of a page of ours, checked against its contract */
    $this->page = function (string $path, string $component, ?User $viewer = null): array {
        app()->forgetScopedInstances();
        PeopleFixtures::web($viewer ?? $this->user);
        [$is, $props] = PeopleFixtures::page($this->base.$path);
        expect($is)->toBe($component)
            ->and($component === 'patient/payments/pay' ? PaymentPagesContract::mismatches($component, $props) : BookingPagesContract::mismatchesFor($component, $props))->toBe([]);

        return $props;
    };
    $this->refuses = fn (User $payer, bool $instead = false): string => Pay::problem(fn () => Pay::start($payer, $this->booking->id, instead: $instead))->problem;
});

// 24 hours after 12:00 in Dhaka (`payments.held_hours`).
const LOOKED_AT_UNTIL = '2027-01-16T06:00:00Z';

it('starts no second payment for it, for nobody of the family', function (): void {
    ($this->risky)();
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);

    expect([($this->refuses)($this->user), ($this->refuses)($caregiver), ($this->refuses)($caregiver, true)])->toBe(['being_checked', 'being_checked', 'being_checked'])
        ->and(Payment::query()->count())->toBe(1);
});

it('takes nothing from the wallet for it either', function (): void {
    ($this->risky)();
    Pay::wallet($this->user->id, 600);

    expect(Pay::problem(fn () => Pay::start($this->user, $this->booking->id, useWallet: true, shown: 0))->problem)->toBe('being_checked')
        ->and(DB::table('bookings')->where('id', $this->booking->id)->value('status'))->toBe('pending_payment');
});

it('says so on the page with the sum, in the app too', function (): void {
    expect(($this->page)("/{$this->booking->id}/pay", 'patient/payments/pay')['checkedUntil'])->toBeNull();
    ($this->risky)();
    $page = ($this->page)("/{$this->booking->id}/pay", 'patient/payments/pay');

    expect([$page['checkedUntil'], $page['firstGoesBack']])->toBe([LOOKED_AT_UNTIL, false])
        ->and(PeopleFixtures::api('get', "/api/v1/bookings/{$this->booking->id}/pay", [], PeopleFixtures::app($this->user))->assertOk()->json('data.checked_until'))->toBe(LOOKED_AT_UNTIL);
});

it('says so on the page of the booking and in the list, and asks for no money there', function (): void {
    expect(($this->page)("/{$this->booking->id}", 'patient/booking/steps')['checkedUntil'])->toBeNull()
        ->and(($this->page)('', 'patient/booking/list')['bookings']['data'][0]['own'])->toBe(['payBy' => $this->booking->pay_by?->toIso8601ZuluString(), 'checkedUntil' => null]);
    ($this->risky)();

    expect(($this->page)("/{$this->booking->id}", 'patient/booking/steps')['checkedUntil'])->toBe(LOOKED_AT_UNTIL)
        ->and(($this->page)('', 'patient/booking/list')['bookings']['data'][0]['own'])->toBe(['payBy' => null, 'checkedUntil' => LOOKED_AT_UNTIL]);
});

it('goes on saying so when the kept time is over', function (): void {
    ($this->risky)();
    $this->clock->set($this->booking->pay_by->addSecond());
    app()->call([new ReleaseUnpaidBookingsJob, 'handle']);

    expect(($this->page)("/{$this->booking->id}", 'patient/booking/show')['own']['checkedUntil'])->toBe(LOOKED_AT_UNTIL);
});

it('can be paid again as soon as the held money goes back, while the time is still kept, and says that this is a new payment', function (): void {
    $payment = ($this->risky)();
    app()->forgetScopedInstances();
    app(DecideHeldPayment::class)->refuse(OfficeFixtures::office(['FIN']), $payment->id, 'The bank said it is not fine.');
    Pay::commitChecks();

    $page = ($this->page)("/{$this->booking->id}/pay", 'patient/payments/pay');
    expect([$page['checkedUntil'], $page['firstGoesBack']])->toBe([null, true])
        ->and(PeopleFixtures::api('get', "/api/v1/bookings/{$this->booking->id}/pay", [], PeopleFixtures::app($this->user))->assertOk()->json('data.first_goes_back'))->toBeTrue()
        ->and(($this->page)("/{$this->booking->id}", 'patient/booking/steps')['checkedUntil'])->toBeNull();
    app()->forgetScopedInstances();
    Pay::paid($this->user, $this->booking->id);
    expect($this->booking->refresh()->status)->toBe('confirmed');
});

it('stays open for a payment when the held money can never buy it, and says that this is a new one: another amount or currency', function (int $paisa, string $currency): void {
    expect(($this->page)("/{$this->booking->id}/pay", 'patient/payments/pay')['firstGoesBack'])->toBeFalse();
    $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
    app()->forgetScopedInstances();
    app(SettlePayment::class)->handle($id, [new BankTry(BankState::Valid, 'B-1', 'V-1', $paisa, $currency)]);
    $page = ($this->page)("/{$this->booking->id}/pay", 'patient/payments/pay');
    expect(Payment::query()->findOrFail($id)->status)->toBe('on_hold')->and([$page['checkedUntil'], $page['firstGoesBack']])->toBe([null, true]);

    app()->forgetScopedInstances();
    Pay::paid($this->user, $this->booking->id);
    expect($this->booking->refresh()->status)->toBe('confirmed');
})->with(['one taka less' => [49900, 'BDT'], 'dollars' => [50000, 'USD']]);

it('offers no "pay again" after a failed try while other money for it is looked at', function (): void {
    $failed = (string) Pay::start($this->user, $this->booking->id)->paymentId;
    Pay::press($failed, PracticeButton::Failed);
    Pay::check($failed);
    $wait = function () use ($failed): ?string {
        app()->forgetScopedInstances();
        PeopleFixtures::web($this->user);

        return PeopleFixtures::page("/app/payments/{$failed}/wait")[1]['payAgainUrl'];
    };
    expect($wait())->toBe("{$this->base}/{$this->booking->id}/pay");
    ($this->risky)();

    expect($wait())->toBeNull();
});
