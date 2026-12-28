<?php

declare(strict_types=1);

use App\Modules\Booking\Jobs\ReleaseUnpaidBookingsJob;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Payments\Actions\Checkout\StopPayment;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Support\Purposes;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/*
 * No payment changes its state without a line in the log, whoever changes it; and what is asked before a lock is asked again behind it.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    /** @return list<string> the state before and after, in order */
    $this->lines = fn (): array => DB::table('audit_logs')->where('action', 'like', 'payment.%')->orderBy('occurred_at')->orderBy('id')->get(['action', 'before', 'after'])
        ->map(static fn (object $line): string => $line->action.': '.(json_decode((string) $line->before, true)['status'] ?? 'new').' > '.json_decode((string) $line->after, true)['status'])->all();
});

it('writes a line for every step of a payment', function (string $case, array $lines): void {
    $first = $case === 'the bank gave no page' ? null : Pay::start($this->user, $this->booking->id);
    switch ($case) {
        case 'a new tap took its place':
            Pay::wallet($this->user->id, 100);
            Pay::start($this->user, $this->booking->id, useWallet: true, shown: 400);
            break;
        case 'the bank gave no page':
            Pay::bank(fn () => throw new GatewayFailed('down'));
            expect(Pay::problem(fn () => Pay::start($this->user, $this->booking->id))->problem)->toBe('no_bank_page');
            break;
        case 'the time ran out':
            $this->clock->set($this->booking->pay_by);
            app()->call([new ReleaseUnpaidBookingsJob, 'handle']);
            Pay::runOut($this->clock, $this->booking);
            break;
        case 'the patient stopped it':
            app(StopPayment::class)->handle($this->user, $first->checkoutId);
            break;
        default:
            Pay::press($first->paymentId, PracticeButton::from($case));
            Pay::check($first->paymentId);
    }
    expect(($this->lines)())->toBe($lines);
})->with([
    'paid' => ['paid', ['payment.started: new > initiated', 'payment.pending: initiated > pending', 'payment.paid: pending > paid']],
    'failed' => ['failed', ['payment.started: new > initiated', 'payment.pending: initiated > pending', 'payment.failed: pending > failed']],
    'replaced' => ['a new tap took its place', ['payment.started: new > initiated', 'payment.pending: initiated > pending', 'payment.cancelled: pending > cancelled',
        'payment.started: new > initiated', 'payment.pending: initiated > pending']],
    'no page' => ['the bank gave no page', ['payment.started: new > initiated', 'payment.failed: initiated > failed']],
    'over' => ['the time ran out', ['payment.started: new > initiated', 'payment.pending: initiated > pending', 'payment.expired: pending > expired']],
    'stopped' => ['the patient stopped it', ['payment.started: new > initiated', 'payment.pending: initiated > pending', 'payment.cancelled: pending > cancelled']],
]);

it('has one place that changes a payment', function (): void {
    foreach (glob(app_path('Modules/Payments/Actions/*/*.php')) ?: [] as $file) {
        expect((string) file_get_contents($file))->not->toMatch('/forceFill\(\[[^\]]*PaymentStatus::/', basename($file));
    }
});

it('does not stop a payment for somebody whose right ended before the lock, or while it was waited for', function (string $when): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
    $started = Pay::start($this->user, $this->booking->id);
    $end = fn (): int => DB::table('caregiver_links')->where('caregiver_user_id', $caregiver->id)->update(['status' => 'revoked', 'revoked_at' => now(), 'ended_by' => $this->user->id]);
    app()->forgetScopedInstances();
    $stop = app(StopPayment::class);
    if ($when === 'before') {
        // Asked once in this request already: the answer is remembered.
        expect(app(BookingAccess::class)->openAsPayer($caregiver, $this->booking->id)->id)->toBe($this->booking->id);
        $end();
    } else {
        $isDone = false;
        DB::listen(function (QueryExecuted $query) use (&$isDone, $end): void {
            if (! $isDone && str_starts_with($query->sql, 'UPDATE bookings SET updated_at')) {
                $isDone = true;
                $end();
            }
        });
    }
    expect(fn () => $stop->handle($caregiver, $started->checkoutId))->toThrow(NotFoundHttpException::class)->and(Pay::basket()[0])->toBe('awaiting_payment');
})->with(['before', 'while']);

it('asks anew who may pay, also when it was answered a moment ago and nobody took a lock in between', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
    app()->forgetScopedInstances();
    $purpose = app(Purposes::class)->of('booking');
    expect($purpose->mayPay($caregiver, $this->booking->id))->toBeTrue();

    DB::table('caregiver_links')->where('caregiver_user_id', $caregiver->id)->update(['status' => 'revoked', 'revoked_at' => now(), 'ended_by' => $this->user->id]);

    expect($purpose->mayPay($caregiver, $this->booking->id))->toBeFalse();
});

it('takes payments before refunds, as every other write does', function (): void {
    $id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
    Pay::press($id);
    MyBookingFixtures::cancel($this->user, $this->booking->id, null);
    Pay::check($id);
    app()->forgetScopedInstances();
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/from "(payments|refunds)".*for update/', $query->sql, $found) === 1) {
            $locks[] = $found[1];
        }
    });
    expect(app(SettleBookingDebts::class)->handle($this->booking->id))->toBeTrue()->and($locks)->toBe(['payments', 'refunds']);
});
