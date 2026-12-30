<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Refunds\RetryRefund;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Http\Support\FinanceRows;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Payments\Support\RefundQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;
use Tests\Support\SslCommerzFake as Bank;

uses(RefreshDatabase::class);

/*
 * A refund that is tried again has more than one number at the bank (plan-WP-13 decisions 24 and 25). Two people read "not arrived" in its
 * panel, and later the bank pays that one after all. So the earlier numbers are asked too: before the next one is sent, and when the
 * newest one came to nothing. No call leaves the house: the answers are written here.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Queue::fake([CheckPaymentJob::class]);
    $this->bank = Bank::boot();
    [$this->ann, $this->ben] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Ben Office')];
    [$this->user, $person] = BookingFixtures::signedUp();
    $booking = Pay::booked($this->user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $id = (string) Pay::start($this->user, $booking->id)->paymentId;
    $payment = Payment::query()->findOrFail($id);
    $this->bank->tries[$payment->tran_id] = [Bank::paid($payment->tran_id)];
    app()->forgetScopedInstances();
    app()->call([new CheckPaymentJob($id), 'handle']);
    $payment->refresh();
    MyBookingFixtures::cancel($this->user, $booking->id, 10000, 'original_method');
    app(SettleBookingDebts::class)->handle($booking->id);

    /** What the bank says about each of its numbers. The first refund gets BANK-1, the second BANK-2. */
    $this->says = [];
    $about = ['APIConnect' => 'DONE', 'bank_tran_id' => $payment->gateway_bank_tran_id];
    $this->bank->meanwhile = function (string $kind) use ($about, $payment): void {
        $calls = array_filter($this->bank->calls, static fn (array $call): bool => $call['kind'] === 'refund');
        if ($kind === 'refund') {
            $this->bank->refund = [...$about, 'trans_id' => $payment->tran_id, 'status' => 'success', 'errorReason' => '', 'refund_ref_id' => 'BANK-'.count($calls)];
        }
        if ($kind === 'refund_state') {
            $ref = $this->bank->calls[array_key_last($this->bank->calls)]['fields']['refund_ref_id'];
            $this->bank->refundState = [...$about, 'tran_id' => $payment->tran_id, 'refund_ref_id' => $ref, 'initiated_on' => '2027-01-15 12:00:00', 'refunded_on' => '2027-01-17 12:00:00',
                'status' => $this->says[$ref]];
        }
    };
    $this->sent = fn (): int => count(array_filter($this->bank->calls, static fn (array $call): bool => $call['kind'] === 'refund'));
    $this->go = function (int $days): void {
        foreach (range(1, $days * 4) as $ignored) {
            $this->clock->advance('6 hours');
            Back::due();
        }
    };
    $this->states = fn (): array => array_column(Pay::refunds(), 1);
    /** The newest refund: sent, cancelled by the bank, and two people read in the panel that nothing arrived. */
    $this->notArrived = function (): void {
        $row = Refund::query()->orderByDesc('id')->firstOrFail();
        app()->forgetScopedInstances();
        $asked = app(TellPanel::class)->ask($this->ann, $row->id, false, 'Not in the panel today.');
        app(DecideApproval::class)->handle($this->ben, $asked->id, true);
        Pay::commitChecks();
    };
    $this->says = ['BANK-1' => 'cancelled'];
    $this->clock->advance('10 minutes');
    Back::due();
    ($this->go)(1);
    ($this->notArrived)();
    expect(($this->states)())->toBe(['failed', 'approved']);
});

afterEach(function (): void {
    Pay::commitChecks();
});

it('is not sent a second time when the bank has paid the first one meanwhile', function (): void {
    $this->says['BANK-1'] = 'refunded';
    ($this->go)(2);

    expect(($this->sent)())->toBe(1)->and(($this->states)())->toBe(['failed', 'succeeded'])->and(Pay::balances())->toBe([])
        ->and(Refund::query()->where('status', 'succeeded')->sole()->gateway_refund_ref)->toBe('BANK-1')
        ->and(Back::told($this->user))->toContain(MoneyNotices::REFUND_ARRIVED);
});

it('waits and is not sent while the first one is on its way after all, and finance is told once', function (): void {
    $this->says['BANK-1'] = 'processing';
    $before = count(Back::told($this->ann));
    ($this->go)(5);
    expect(($this->sent)())->toBe(1)->and(($this->states)())->toBe(['failed', 'approved'])->and(Back::told($this->ann))->toHaveCount($before + 1);

    // Asked less often from day to day, three days apart at most.
    $this->says['BANK-1'] = 'refunded';
    ($this->go)(3);
    expect(($this->sent)())->toBe(1)->and(($this->states)())->toBe(['failed', 'succeeded'])->and(Pay::balances())->toBe([]);
});

it('is not sent while the bank gives no clear word about the first one: we do not know is not a no', function (string $how): void {
    $how === 'no answer' ? $this->bank->silent = ['refund_state'] : $this->says['BANK-1'] = 'a new word';
    $before = count(Back::told($this->ann));
    ($this->go)(5);
    expect(($this->sent)())->toBe(1)->and(($this->states)())->toBe(['failed', 'approved'])->and(Back::told($this->ann))->toHaveCount($before + 1)
        ->and(Pay::balances())->toBe([1100 => 500, 2210 => 500]);

    $this->bank->silent = [];
    $this->says['BANK-1'] = 'refunded';
    ($this->go)(3);
    expect(($this->sent)())->toBe(1)->and(($this->states)())->toBe(['failed', 'succeeded'])->and(Pay::balances())->toBe([]);
})->with(['no answer', 'a new word']);

it('is sent by itself when the bank says no after all', function (): void {
    $this->says['BANK-1'] = 'a new word';
    ($this->go)(2);
    $this->says = ['BANK-1' => 'cancelled', 'BANK-2' => 'refunded'];
    ($this->go)(4);
    expect(($this->sent)())->toBe(2)->and(($this->states)())->toBe(['failed', 'succeeded'])->and(Pay::balances())->toBe([]);
});

it('is sent when the first one came to nothing, and ends when the bank pays either of them', function (string $paid): void {
    $this->says['BANK-2'] = 'cancelled';
    ($this->go)(2);
    expect(($this->sent)())->toBe(2)->and(($this->states)())->toBe(['failed', 'initiated'])->and(Pay::balances())->toBe([1100 => 500, 2210 => 500]);

    $this->says[$paid] = 'refunded';
    ($this->go)(1);
    expect(($this->states)())->toBe(['failed', 'succeeded'])->and(Pay::balances())->toBe([])
        ->and(Refund::query()->where('status', 'succeeded')->sole()->gateway_refund_ref)->toBe($paid)
        ->and(array_unique(array_column(Back::differences(), 1)))->not->toContain('open');
})->with(['BANK-1', 'BANK-2']);

it('is not ended by the first one while it is on its way itself: that would hide money that goes twice', function (): void {
    $this->says['BANK-2'] = 'processing';
    ($this->go)(2);
    $this->says['BANK-1'] = 'refunded';
    ($this->go)(1);

    expect(($this->sent)())->toBe(2)->and(($this->states)())->toBe(['failed', 'initiated']);
});

it('is not sent by the button of finance either when an earlier number has been paid', function (): void {
    Pay::set('refunds.retry_count', 1);
    $this->says['BANK-2'] = 'cancelled';
    ($this->go)(2);
    ($this->notArrived)();
    $parked = Refund::query()->where('status', 'approved')->sole();
    $this->says['BANK-1'] = 'refunded';
    expect(Pay::problem(fn () => app(RetryRefund::class)->again($this->ann, $parked->id))->problem)->toBe('bank_says_arrived');

    expect(($this->sent)())->toBe(2)->and(($this->states)())->toBe(['failed', 'failed', 'succeeded'])->and(Pay::balances())->toBe([]);
});

/*
 * Every way out of a refund that is decided and not on its way. RefundWaysTest finds new ones.
 */
describe('every way out', function (): void {
    beforeEach(function (): void {
        Pay::set('refunds.retry_count', 1);
        $this->says['BANK-2'] = 'cancelled';
        ($this->go)(2);
        ($this->notArrived)();
        $this->parked = Refund::query()->where('status', 'approved')->sole();
        expect(($this->states)())->toBe(['failed', 'failed', 'approved'])->and($this->parked->next_check_at)->toBeNull()->and(($this->sent)())->toBe(2);
        $this->leave = [
            'finance sends it again' => fn () => app(RetryRefund::class)->again($this->ann, $this->parked->id),
            'finance puts it into the wallet' => fn () => app(RetryRefund::class)->intoWallet($this->ann, $this->parked->id, 'The patient said yes on the phone.'),
            'the scheduler' => function (): void {
                $this->parked->forceFill(['next_check_at' => $this->clock->now()])->save();
                Back::due();
            },
        ];
        $this->owed = [1100 => 500, 2210 => 500];
    });

    it('stays shut while the bank does not say no about every number', function (string $way, string $word, string $problem): void {
        $this->says['BANK-1'] = $word;
        app()->forgetScopedInstances();
        $way === 'the scheduler' ? $this->leave[$way]() : expect(Pay::problem($this->leave[$way])->problem)->toBe($problem);

        expect(($this->sent)())->toBe(2)->and(($this->states)())->toBe(['failed', 'failed', 'approved'])->and(Pay::balances())->toBe($this->owed);
    })->with(['finance sends it again', 'finance puts it into the wallet', 'the scheduler'])
        ->with(['on its way' => ['processing', 'bank_still_working'], 'nobody knows' => ['a new word', 'bank_gives_no_answer']]);

    it('writes it down as arrived when the bank has paid any of them, also when it is silent about another', function (string $way): void {
        $this->says = ['BANK-1' => 'refunded', 'BANK-2' => 'a new word'];
        app()->forgetScopedInstances();
        $way === 'the scheduler' ? $this->leave[$way]() : expect(Pay::problem($this->leave[$way])->problem)->toBe('bank_says_arrived');

        expect(($this->sent)())->toBe(2)->and(($this->states)())->toBe(['failed', 'failed', 'succeeded'])->and(Pay::balances())->toBe([])
            ->and(Refund::query()->where('status', 'succeeded')->sole()->only(['gateway_refund_ref', 'destination']))->toBe(['gateway_refund_ref' => 'BANK-1', 'destination' => 'original_method']);
    })->with(['finance sends it again', 'finance puts it into the wallet', 'the scheduler']);

    it('opens when the bank says no about every number', function (string $way): void {
        app()->forgetScopedInstances();
        $this->leave[$way]();
        Pay::commitChecks();
        $isWallet = $way === 'finance puts it into the wallet';

        expect(($this->sent)())->toBe($isWallet ? 2 : 3)->and(Pay::balances())->toBe($isWallet ? [1100 => 500, 2200 => 500] : $this->owed);
    })->with(['finance sends it again', 'finance puts it into the wallet', 'the scheduler']);

    it('is never open to the payer, who chooses only before the first try', function (): void {
        $this->says['BANK-1'] = 'processing';
        expect(fn () => app(RetryRefund::class)->intoWalletByPayer($this->user, $this->parked->id))->toThrow(NotFoundHttpException::class)
            ->and(app(RetryRefund::class)->mayTakeWallet($this->user, $this->parked))->toBeFalse()->and(Pay::balances())->toBe($this->owed);
    });
});

/*
 * The bank may not know a number after months. Then two people look into its panel, as for a refund on its way (TellPanel).
 */
describe('nobody knows, for a long time', function (): void {
    beforeEach(function (): void {
        $this->says['BANK-1'] = 'a new word';
        ($this->go)(2);
        $this->waits = Refund::query()->where('status', 'approved')->sole();
        $this->ask = function (bool $arrived = false, ?User $by = null): MoneyApproval {
            app()->forgetScopedInstances();

            return app(TellPanel::class)->ask($by ?? $this->ann, $this->waits->id, $arrived, 'Not in the panel, picture 12 of today.');
        };
        $this->agree = function (MoneyApproval $row, User $by): void {
            app()->forgetScopedInstances();
            app(DecideApproval::class)->handle($by, $row->id, true);
            Pay::commitChecks();
        };
        $this->row = fn (): array => app(FinanceRows::class)->refunds($this->ann, app(RefundQueue::class)->stuck()->get())[0] ?? [];
    });

    it('is let go by two people with the words of the panel, and leaves once', function (): void {
        $number = Refund::query()->where('status', 'failed')->sole()->gateway_refund_no;
        expect(($this->row)())->toMatchArray(['stuck' => 'unclear', 'bankNumber' => $number])->and(($this->row)()['panelUrl'])->toEndWith("refunds/{$this->waits->id}/panel");
        $asked = ($this->ask)();
        expect(($this->row)()['panelUrl'])->toBeNull()->and(Pay::problem(fn () => ($this->agree)($asked, $this->ann))->problem)->toBe('second_person_same')->and(($this->sent)())->toBe(1);

        ($this->agree)($asked, $this->ben);
        $this->says['BANK-2'] = 'refunded';
        ($this->go)(1);
        expect(($this->sent)())->toBe(2)->and(($this->states)())->toBe(['failed', 'succeeded'])->and(Pay::balances())->toBe([])
            // Which numbers were looked for stands in the row of the two people; the audit log has the event.
            ->and($asked->refresh()->payload['earlier'])->toBe([$number])->and(DB::table('audit_logs')->where('action', 'refund.earlier_released')->where('subject_id', $this->waits->id)->count())->toBe(1)
            ->and($asked->refresh()->only(['reason', 'requested_by', 'decided_by']))->toBe(['reason' => 'Not in the panel, picture 12 of today.', 'requested_by' => $this->ann->id, 'decided_by' => $this->ben->id]);
    });

    it('is not let go before the hours for a held payment are over', function (): void {
        Pay::set('payments.held_hours', 72);
        expect(($this->row)()['panelUrl'])->toBeNull()->and(Pay::problem(fn () => ($this->ask)())->problem)->toBe('panel_too_early')->and(MoneyApproval::query()->where('status', 'pending')->count())->toBe(0);
        ($this->go)(2);
        expect(($this->ask)()->status)->toBe('pending');
    });

    it('ends as arrived when the panel says so', function (): void {
        ($this->agree)(($this->ask)(true), $this->ben);
        expect(($this->sent)())->toBe(1)->and(($this->states)())->toBe(['failed', 'succeeded'])->and(Pay::balances())->toBe([])
            ->and(Refund::query()->where('status', 'succeeded')->sole()->gateway_refund_ref)->toBe('BANK-1');
    });

    it('believes the bank more than the panel, also after two people have let it go', function (string $word, string $problem): void {
        $asked = ($this->ask)();
        $this->says['BANK-1'] = $word;
        expect(Pay::problem(fn () => ($this->agree)($asked, $this->ben))->problem)->toBe($problem)->and(($this->sent)())->toBe(1);

        $this->says['BANK-1'] = 'a new word';
        if ($word === 'processing') {
            ($this->agree)($asked, $this->ben);
            $this->says['BANK-1'] = 'refunded';
            ($this->go)(1);
        }
        expect(($this->sent)())->toBe(1)->and(($this->states)())->toBe(['failed', 'succeeded'])->and(Pay::balances())->toBe([]);
    })->with([['processing', 'bank_still_working'], ['refunded', 'bank_says_arrived']]);

    it('counts for the numbers that were looked at, and for no other', function (): void {
        ($this->agree)(($this->ask)(), $this->ben);
        $this->says['BANK-2'] = 'cancelled';
        ($this->go)(1);
        ($this->notArrived)();
        // The second number was cancelled when two people looked, and says something new now. The first one is settled.
        $this->says['BANK-2'] = 'a new word';
        ($this->go)(3);
        expect(($this->sent)())->toBe(2)->and(($this->states)())->toBe(['failed', 'failed', 'approved'])
            ->and(($this->row)()['bankNumber'])->toBe(Refund::query()->where('gateway_refund_ref', 'BANK-2')->sole()->gateway_refund_no);
    });
});
