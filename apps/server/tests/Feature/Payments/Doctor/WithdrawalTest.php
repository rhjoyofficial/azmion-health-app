<?php

declare(strict_types=1);

use App\Modules\Payments\Actions\Withdrawals\AskWithdrawal;
use App\Modules\Payments\Actions\Withdrawals\CancelWithdrawal;
use App\Modules\Payments\Actions\Withdrawals\DecideWithdrawal;
use App\Modules\Payments\Models\WithdrawalRequest;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;

/*
 * A doctor asks for ready money and finance answers (plan-WP-13 decision 38, FR-PAY-10, P14 and P15). The books stand still until the yes, a
 * request that is not covered any more goes back, and nobody answers for themselves.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    $this->doctor = Earn::doctor(3000);
    $this->finance = OfficeFixtures::office(['FIN'], 'Finance One');
    $this->decide = function () {
        app()->forgetScopedInstances();

        return app(DecideWithdrawal::class);
    };
});

it('writes the request and moves nothing', function (): void {
    $request = Earn::ask($this->doctor, 2500);

    expect($request->refresh()->only(['doctor_id', 'amount_taka', 'available_at_request_taka', 'minimum_taka_snapshot', 'status']))
        ->toBe(['doctor_id' => $this->doctor, 'amount_taka' => 2500, 'available_at_request_taka' => 3000, 'minimum_taka_snapshot' => 1000, 'status' => 'requested'])
        ->and(Earn::books($this->doctor))->toBe([0, 3000, 0]);
});

it('says how much is missing below the minimum', function (): void {
    $poor = Earn::doctor(640);

    $problem = Pay::problem(fn () => Earn::ask($poor, 500));

    expect([$problem->problem, $problem->status, $problem->field, $problem->facts])->toBe(['withdrawal_too_early', 422, 'amount_taka', ['needed_taka' => 360, 'minimum_taka' => 1000]]);
});

it('counts what is missing from below zero', function (): void {
    $owes = Earn::doctor(-200);

    expect(Pay::problem(fn () => Earn::ask($owes, 500))->facts['needed_taka'])->toBe(1200);
});

it('refuses more than there is, nothing, and less than nothing', function (int $taka): void {
    $problem = Pay::problem(fn () => Earn::ask($this->doctor, $taka));

    expect([$problem->problem, $problem->status, $problem->facts])->toBe(['withdrawal_too_much', 422, ['ready_taka' => 3000]])->and(WithdrawalRequest::query()->exists())->toBeFalse();
})->with([3001, 0, -5]);

it('lets a doctor ask for less than the minimum when the balance reaches it', function (): void {
    expect(Earn::ask($this->doctor, 300)->amount_taka)->toBe(300);
});

it('keeps one open request', function (): void {
    Earn::ask($this->doctor, 1000);

    expect(Pay::problem(fn () => Earn::ask($this->doctor, 1000))->problem)->toBe('withdrawal_open');
});

it('wants an account first', function (): void {
    $doctor = CalendarFixtures::doctor();
    Earn::ready($doctor, 3000);

    expect(Pay::problem(fn () => Earn::ask($doctor, 1000))->problem)->toBe('payout_no_account_own');
});

it('is for doctors only', function (): void {
    [$patient] = BookingFixtures::patient();

    expect(fn () => app(AskWithdrawal::class)->handle($patient, 1000))->toThrow(NotFoundHttpException::class);
});

it('moves the money aside when finance agrees', function (): void {
    $request = Earn::ask($this->doctor, 2500);

    expect(($this->decide)()->approve($this->finance, $request->id))->toBeTrue()
        ->and(Earn::books($this->doctor))->toBe([0, 500, 2500])
        ->and($request->refresh()->only(['status', 'decided_by']))->toBe(['status' => 'approved', 'decided_by' => $this->finance->id])
        ->and($request->approval_entry_id)->not->toBeNull();
});

it('sends a request back that is not covered any more', function (): void {
    $request = Earn::ask($this->doctor, 2500);
    Earn::ready($this->doctor, -600);

    expect(($this->decide)()->approve($this->finance, $request->id))->toBeFalse()
        ->and(Earn::books($this->doctor))->toBe([0, 2400, 0])
        ->and($request->refresh()->only(['status', 'reject_reason']))->toBe(['status' => 'rejected', 'reject_reason' => 'not_covered'])
        // The way is free for a new one.
        ->and(Earn::ask($this->doctor, 2400)->status)->toBe('requested');
});

it('answers a request once', function (): void {
    $request = Earn::approved($this->finance, $this->doctor, 1000);

    expect(Pay::problem(fn () => ($this->decide)()->approve($this->finance, $request->id))->problem)->toBe('withdrawal_moved')->and(Earn::books($this->doctor))->toBe([0, 2000, 1000]);
});

it('refuses with a reason, before and after the yes, until it is in a batch', function (bool $approvedFirst): void {
    $request = $approvedFirst ? Earn::approved($this->finance, $this->doctor, 1000) : Earn::ask($this->doctor, 1000);

    ($this->decide)()->reject($this->finance, $request->id, 'The name of the account is not yours.');

    expect($request->refresh()->only(['status', 'reject_reason']))->toBe(['status' => 'rejected', 'reject_reason' => 'The name of the account is not yours.'])
        ->and(Earn::books($this->doctor))->toBe([0, 3000, 0])
        ->and(DB::table('journal_entries')->where('kind', 'payout_failed')->count())->toBe($approvedFirst ? 1 : 0);
})->with(['before' => false, 'after' => true]);

it('lets nobody answer for themselves, also with another login of the same phone', function (): void {
    $request = Earn::ask($this->doctor, 1000);
    Pay::samePhone($this->finance, Earn::login($this->doctor));

    expect(Pay::problem(fn () => ($this->decide)()->approve($this->finance, $request->id))->problem)->toBe('own_money')
        ->and(Pay::problem(fn () => ($this->decide)()->reject($this->finance, $request->id, 'Not covered by the rules.'))->problem)->toBe('own_money')
        ->and(Earn::status($request))->toBe('requested');
});

it('gives the money back when the doctor takes the request back', function (bool $approvedFirst): void {
    $request = $approvedFirst ? Earn::approved($this->finance, $this->doctor, 1000) : Earn::ask($this->doctor, 1000);

    app(CancelWithdrawal::class)->handle(Earn::login($this->doctor), $request->id);

    expect(Earn::status($request))->toBe('cancelled')->and(Earn::books($this->doctor))->toBe([0, 3000, 0]);
})->with(['before the yes' => false, 'after the yes' => true]);

it('lets a doctor take back only the own request, and only while it is in no batch', function (): void {
    $request = Earn::approved($this->finance, $this->doctor, 1000);
    $other = Earn::doctor(1000);
    expect(fn () => app(CancelWithdrawal::class)->handle(Earn::login($other), $request->id))->toThrow(NotFoundHttpException::class);

    Earn::batch($this->finance, $request);

    expect(Pay::problem(fn () => app(CancelWithdrawal::class)->handle(Earn::login($this->doctor), $request->id))->problem)->toBe('withdrawal_moved')
        ->and(Pay::problem(fn () => ($this->decide)()->reject($this->finance, $request->id, 'Too late for this one.'))->problem)->toBe('withdrawal_moved')
        ->and(Earn::books($this->doctor))->toBe([0, 2000, 1000]);
});
