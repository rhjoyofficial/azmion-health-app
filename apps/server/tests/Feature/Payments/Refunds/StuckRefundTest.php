<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Refunds\RetryRefund;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\RefundOrder;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Gateway\PracticeGateway;
use App\Modules\Payments\Gateway\PracticeRefund;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\MoneyNotices;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * What people do about a refund that does not arrive (plan-WP-13 decisions 23 to 25): the patient takes the wallet before it was sent;
 * finance sends it again or puts it into the wallet after our tries; and two people say what stands in the panel of the bank.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->ann, $this->ben] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Ben Office')];
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $this->payment = Pay::paid($this->user, $booking->id);
    MyBookingFixtures::cancel($this->user, $booking->id, 10000, 'original_method');
    app(SettleBookingDebts::class)->handle($booking->id);
    $this->refund = Refund::query()->sole();
    $this->owed = [1100 => 500, 2210 => 500];
    $this->word = fn (Closure $do): string => Pay::problem($do)->problem;
    /** The bank refused it as often as we try by ourselves. */
    $this->parked = function (): Refund {
        Pay::set('refunds.retry_count', 1);
        Back::play(PracticeRefund::Refused);
        $this->clock->advance('10 minutes');
        Back::send($this->refund->id);
        Back::play(PracticeRefund::Refunded);

        return Refund::query()->where('status', 'approved')->sole();
    };
    /** The bank cancelled it, and nobody knows who has the money. */
    $this->unclear = function (): Refund {
        Back::play(PracticeRefund::Cancelled);
        $this->clock->advance('10 minutes');
        Back::send($this->refund->id);
        $this->clock->advance('6 hours');

        return Back::ask($this->refund->id);
    };
    $this->tell = function (bool $arrived, ?User $by = null): MoneyApproval {
        app()->forgetScopedInstances();

        return app(TellPanel::class)->ask($by ?? $this->ann, $this->refund->id, $arrived, 'Seen in the panel today.');
    };
    $this->answer = function (MoneyApproval $row, bool $agrees, ?User $by = null): void {
        app()->forgetScopedInstances();
        app(DecideApproval::class)->handle($by ?? $this->ben, $row->id, $agrees);
        Pay::commitChecks();
    };
});

afterEach(function (): void {
    Pay::commitChecks();
});

describe('the wallet instead of the card', function (): void {
    beforeEach(function (): void {
        $this->toWallet = fn (?User $by = null): Refund => app(RetryRefund::class)->intoWalletByPayer($by ?? $this->user, $this->refund->id);
    });

    it('is a tap of the payer before it was sent, and the money is there at once', function (): void {
        expect(app(RetryRefund::class)->mayTakeWallet($this->user, $this->refund))->toBeTrue()
            ->and(app(RetryRefund::class)->sentAt($this->refund)?->equalTo($this->clock->now()->addMinutes(10)))->toBeTrue();
        $into = ($this->toWallet)();
        $after = [['patient_cancel', 'rejected', 500, 0, 0], ['patient_cancel', 'succeeded', 500, 500, 0]];
        expect(Pay::refunds())->toBe($after)->and(Pay::balances())->toBe([1100 => 500, 2200 => 500]);
        $this->clock->advance('1 day');
        Back::due();
        // Pressed again: it is done, and nothing is wrong.
        expect(Back::taken())->toBe(0)->and(($this->toWallet)()->id)->toBe($into->id)->and(Pay::refunds())->toBe($after)->and(Pay::balances())->toBe([1100 => 500, 2200 => 500]);
    });

    it('is too late when it was sent', function (): void {
        $this->clock->advance('10 minutes');
        Back::send($this->refund->id);
        expect(($this->word)($this->toWallet))->toBe('refund_sent')->and(app(RetryRefund::class)->mayTakeWallet($this->user, $this->refund->refresh()))->toBeFalse()->and(Pay::balances())->toBe($this->owed);
    });

    it('is nobody else\'s', function (string $who): void {
        $other = $who === 'a stranger' ? BookingFixtures::signedUp()[0] : BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
        expect(fn () => ($this->toWallet)($other))->toThrow(NotFoundHttpException::class)->and(app(RetryRefund::class)->mayTakeWallet($other, $this->refund))->toBeFalse();
    })->with(['a stranger', 'a caregiver']);

    it('is not offered when the money bought nothing, or when the website gives everything back to the card', function (string $case): void {
        if ($case === 'the card only') {
            Pay::set('refunds.destination', 'original_method');
        } else {
            DB::table('persons')->where('id', $this->person->id)->update(['deleted_at' => $this->clock->now()]);
        }
        expect(app(RetryRefund::class)->mayTakeWallet($this->user, $this->refund))->toBeFalse()->and(fn () => ($this->toWallet)())->toThrow(NotFoundHttpException::class);
    })->with(['the card only', 'a person who is removed']);
});

it('tells the payer that the bank is still checking when a first try carries a number', function (PracticeRefund $how): void {
    // No code of today makes such a row. The door asks all the same, so a later way that makes one cannot pay twice.
    Back::play($how);
    try {
        app(PracticeGateway::class)->refund(new RefundOrder('R-OWN', (string) $this->payment->gateway_bank_tran_id, 500));
    } catch (GatewayFailed) {
        // Taken, and no answer.
    }
    $this->refund->forceFill(['gateway_refund_no' => 'R-OWN'])->save();

    expect(($this->word)(fn () => app(RetryRefund::class)->intoWalletByPayer($this->user, $this->refund->id)))->toBe('bank_checks_refund')
        ->and($this->refund->refresh()->status)->toBe('approved')->and(Pay::balances())->toBe($this->owed);
})->with(['on its way' => PracticeRefund::OnItsWay, 'nobody knows' => PracticeRefund::NoAnswer]);

describe('finance, after our tries', function (): void {
    it('sends it again, once', function (): void {
        $row = ($this->parked)();
        $this->clock->advance('20 days');
        Back::due();
        expect(Back::taken())->toBe(0);
        app(RetryRefund::class)->again($this->ann, $row->id);
        // The queue of a test runs at once.
        expect($row->refresh()->status)->toBe('initiated')->and(Back::taken())->toBe(1)->and(($this->word)(fn () => app(RetryRefund::class)->again($this->ben, $row->id)))->toBe('refund_not_parked');
        $this->clock->advance('6 hours');
        Back::due();
        expect($row->refresh()->status)->toBe('succeeded')->and(Pay::balances())->toBe([]);
    });

    it('puts it into the wallet with the yes of the patient written down', function (): void {
        $row = ($this->parked)();
        app(RetryRefund::class)->intoWallet($this->ann, $row->id, 'The patient said yes on the phone.');
        expect(Pay::balances())->toBe([1100 => 500, 2200 => 500])->and(array_column(Pay::refunds(), 1))->toBe(['failed', 'rejected', 'succeeded'])
            ->and(Refund::query()->where('status', 'succeeded')->sole()->rule_snapshot['note'])->toBe('The patient said yes on the phone.')
            ->and(DB::table('audit_logs')->where('action', 'refund.into_wallet')->sole()->reason)->toBeNull()
            ->and(($this->word)(fn () => app(RetryRefund::class)->intoWallet($this->ann, $row->id, 'The patient said yes on the phone.')))->toBe('refund_not_parked');
    });

    it('waits until our own tries are over', function (): void {
        foreach (['again', 'intoWallet'] as $what) {
            expect(($this->word)(fn () => app(RetryRefund::class)->{$what}($this->ann, $this->refund->id, ...($what === 'again' ? [] : ['The patient said yes.']))))->toBe('refund_not_parked');
        }
    });

    it('is not on the side of the patient, and holds the right', function (): void {
        $row = ($this->parked)();
        Pay::samePhone($this->ann, $this->user);
        expect(($this->word)(fn () => app(RetryRefund::class)->again($this->ann, $row->id)))->toBe('own_money')
            ->and(($this->word)(fn () => app(RetryRefund::class)->intoWallet($this->ann, $row->id, 'The patient said yes.')))->toBe('own_money')
            ->and(fn () => app(RetryRefund::class)->again(OfficeFixtures::office(['OPS'], 'Cem Office'), $row->id))->toThrow(AuthorizationException::class);
    });
});

describe('the panel of the bank', function (): void {
    it('says arrived: two people, then the books say so too', function (): void {
        ($this->unclear)();
        $row = ($this->tell)(true);
        expect($this->refund->refresh()->status)->toBe('initiated')->and(Pay::balances())->toBe($this->owed)->and(($this->word)(fn () => ($this->answer)($row, true, $this->ann)))->toBe('second_person_same');
        ($this->answer)($row, true);
        $difference = MoneyDifference::query()->sole();
        expect($this->refund->refresh()->status)->toBe('succeeded')->and(Pay::balances())->toBe([])->and($this->payment->refresh()->status)->toBe('refunded')
            ->and([$difference->status, $difference->solved_by, $difference->note])->toBe(['solved', $this->ben->id, 'Seen in the panel today.'])
            ->and(Back::told($this->user))->toContain(MoneyNotices::REFUND_ON_ITS_WAY);
    });

    it('says not arrived: two people, and then it is sent a second time, once', function (): void {
        ($this->unclear)();
        ($this->answer)(($this->tell)(false), true);
        expect(array_column(Pay::refunds(), 1))->toBe(['failed', 'approved'])->and(Pay::balances())->toBe($this->owed)->and(Back::taken())->toBe(1);
        Back::play(PracticeRefund::Refunded);
        $this->clock->advance('1 day');
        Back::due();
        $this->clock->advance('6 hours');
        Back::due();
        expect(array_column(Pay::refunds(), 1))->toBe(['failed', 'succeeded'])->and(Back::taken())->toBe(2)->and(Pay::balances())->toBe([]);
    });

    it('is not believed when the second person says no', function (): void {
        ($this->unclear)();
        ($this->answer)(($this->tell)(false), false);
        $this->clock->advance('30 days');
        Back::due();
        expect(array_column(Pay::refunds(), 1))->toBe(['initiated'])->and(Back::taken())->toBe(1)->and(MoneyDifference::query()->sole()->status)->toBe('open');
        expect(($this->tell)(true, $this->ben)->status)->toBe('pending');
    });

    it('is asked for only when nobody knows', function (): void {
        expect(($this->word)(fn () => ($this->tell)(true)))->toBe('nothing_waits');
        $this->clock->advance('10 minutes');
        Back::send($this->refund->id);
        expect(($this->word)(fn () => ($this->tell)(true)))->toBe('nothing_waits');
    });

    it('waits for one answer at a time, and the word of the bank ends the waiting', function (): void {
        Pay::set('refunds.on_its_way_days', 1);
        Back::play(PracticeRefund::OnItsWay);
        $this->clock->advance('10 minutes');
        Back::send($this->refund->id);
        $this->clock->advance('25 hours');
        Back::due();
        $row = ($this->tell)(false);
        expect(($this->word)(fn () => ($this->tell)(true, $this->ben)))->toBe('waits_already');
        Back::play(PracticeRefund::Refunded);
        $this->clock->advance('1 day');
        Back::due();
        // The bank says done meanwhile: the yes to "not arrived" may not make a second refund of it.
        expect($this->refund->refresh()->status)->toBe('succeeded')->and($row->refresh()->status)->toBe('expired')->and(($this->word)(fn () => ($this->answer)($row, true)))->toBe('nothing_waits')
            ->and(Refund::query()->count())->toBe(1);
    });

    it('is not told or confirmed by the side of the patient', function (): void {
        ($this->unclear)();
        Pay::samePhone($this->ann, BookingFixtures::caregiver($this->person, ['bookings']));
        expect(($this->word)(fn () => ($this->tell)(true)))->toBe('own_money');
        $cem = OfficeFixtures::office(['FIN'], 'Cem Office');
        $row = ($this->tell)(true, $cem);
        expect(($this->word)(fn () => ($this->answer)($row, true, $this->ann)))->toBe('own_money');
    });
});

it('gives money that bought nothing into the wallet only after the bank refused it', function (): void {
    // Paid twice: the second payment goes back to its card.
    [$other, $person] = BookingFixtures::signedUp();
    $booking = Pay::booked($other, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-18 09:00'));
    $first = (string) Pay::start($other, $booking->id)->paymentId;
    Pay::press($first, PracticeButton::Twice);
    Pay::check($first);
    $extra = Payment::query()->where('unused_reason', 'paid_twice')->sole();
    $row = Refund::query()->where('payment_id', $extra->id)->sole();
    expect(app(RetryRefund::class)->mayTakeWallet($other, $row))->toBeFalse()->and(fn () => app(RetryRefund::class)->intoWalletByPayer($other, $row->id))->toThrow(NotFoundHttpException::class);

    Pay::set('refunds.retry_count', 1);
    Back::play(PracticeRefund::Refused, $extra);
    $this->clock->advance('10 minutes');
    Back::send($row->id);
    $parked = Refund::query()->where('retry_of_id', $row->id)->sole();
    app(RetryRefund::class)->intoWallet($this->ann, $parked->id, 'The patient said yes on the phone.');
    expect(Refund::query()->where('retry_of_id', $parked->id)->sole()->only(['status', 'destination', 'amount_taka']))->toBe(['status' => 'succeeded', 'destination' => 'wallet', 'amount_taka' => 500]);
});
