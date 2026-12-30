<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingMoney;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Payments\Actions\Dues\WaiveDue;
use App\Modules\Payments\Actions\Refunds\DecideRefund;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Actions\Wallet\AdjustWallet;
use App\Modules\Payments\Events\RefundDecided;
use App\Modules\Payments\Events\RefundDone;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\NoShowFixtures as N;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * What an overruled no-show costs (plan-WP-12 decision 42, plan-WP-13 decisions 26 and 44): more than the rule gave is a gift of ours, so
 * above the sum of one person a second one has to agree, exactly as for a cancel of the office. The rule keeps the whole price here.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->clock = Pay::boot();
    Event::fake([RefundDecided::class, RefundDone::class]);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    // Finance alone holds no key to cancel a booking, and may overrule a no-show.
    [$this->ann, $this->ben] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Ben Office')];
    $this->missed = function (int $feeTaka, string $at = '2027-01-17 09:00', Presence $presence = Presence::PatientMissing): Booking {
        $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, $at));
        DB::table('bookings')->where('id', $booking->id)->update(['fee_taka' => $feeTaka]);
        Pay::paid($this->user, $booking->id, shown: $feeTaka);
        N::presence($presence);
        $this->clock->set($booking->refresh()->scheduled_start->addMinutes(10));
        N::check();
        app()->forgetScopedInstances();

        return $booking->refresh();
    };
    $this->settle = fn (Booking $booking): bool => app(SettleBookingDebts::class)->handle($booking->id);
    $this->answer = function (Booking $booking, bool $agrees, ?User $by = null): void {
        app()->forgetScopedInstances();
        app(DecideRefund::class)->handle($by ?? $this->ben, Pay::waitingRow($booking->id), $agrees);
    };
});

afterEach(function (): void {
    Pay::commitChecks();
});

it('knows the share of the rule and who gave more', function (Presence $presence, string $party, int $given, int $rule): void {
    $booking = ($this->missed)(500, presence: $presence);
    $debt = fn () => DB::transaction(fn () => app(BookingMoney::class)->lock($booking->id));
    expect($debt())->ruleBp->toBe($debt()->refundBp)->decidedBy->toBeNull()->isOver->toBeTrue();
    N::overrule($this->ann, $booking, $party, $given);
    expect($debt())->refundBp->toBe($given)->ruleBp->toBe($rule)->decidedBy->toBe($this->ann->id);
})->with([
    'more than nothing for a patient who did not come' => [Presence::PatientMissing, 'patient', 5000, 0],
    'less than everything for a doctor who did come' => [Presence::DoctorMissing, 'doctor', 4000, 4000],
    'as much as the rule' => [Presence::DoctorMissing, 'doctor', 10000, 10000],
]);

it('pays what the rule gives without anybody, however much it is', function (): void {
    $booking = ($this->missed)(5000, presence: Presence::DoctorMissing);
    expect(($this->settle)($booking))->toBeTrue()->and(Pay::refunds())->toBe([['doctor_no_show', 'approved', 5000, 0, 5000]])
        ->and(app(TwoPeople::class)->needsSecond($this->user->id, 2000))->toBeFalse();
});

it('pays a small gift at once, and counts it for the day', function (): void {
    [$first, $second] = [($this->missed)(1900), ($this->missed)(1900, '2027-01-17 09:30')];
    N::overrule($this->ann, $first, 'patient', 10000);
    N::overrule($this->ben, $second, 'patient', 10000);
    expect(($this->settle)($first))->toBeTrue()->and(($this->settle)($second))->toBeFalse()
        ->and(array_column(Pay::refunds(), 1))->toBe(['approved', 'requested'])
        ->and(app(TwoPeople::class)->needsSecond($this->user->id, 101))->toBeTrue();
});

it('counts together with what finance gives the same payer by hand on that day, whichever comes first', function (): void {
    $goodwill = function (int $taka): bool {
        app()->forgetScopedInstances();

        return app(AdjustWallet::class)->handle($this->ben, $this->user->id, 'up', $taka, 'The call broke down twice.');
    };
    [$first, $second] = [($this->missed)(1000), ($this->missed)(700, '2027-01-17 09:30')];
    N::overrule($this->ann, $first, 'patient', 10000);
    N::overrule($this->ann, $second, 'patient', 10000);

    // 1,000 for the no-show and 500 into the wallet: 1,500 of the 2,000 of one person.
    expect(($this->settle)($first))->toBeTrue()->and($goodwill(500))->toBeTrue()->and($goodwill(501))->toBeFalse();
    app()->forgetScopedInstances();
    // The next no-show would make it 2,200.
    expect(($this->settle)($second))->toBeFalse()->and(Pay::refunds())->toBe([['patient_no_show', 'approved', 1000, 0, 1000], ['patient_no_show', 'requested', 700, 0, 0]]);
});

it('counts an open amount that was let go too', function (): void {
    $booking = ($this->missed)(1500);
    $due = Pay::due(Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-19 09:00')), 501);
    expect(app(WaiveDue::class)->handle($this->ben, $due->id, 'The call broke down twice.'))->toBeTrue();
    N::overrule($this->ann, $booking, 'patient', 10000);
    expect(($this->settle)($booking))->toBeFalse()->and(array_column(Pay::refunds(), 1))->toBe(['requested']);
});

describe('a gift above the sum of one person', function (): void {
    beforeEach(function (): void {
        $this->booking = ($this->missed)(5000);
        N::overrule($this->ann, $this->booking, 'patient', 10000);
        expect(($this->settle)($this->booking))->toBeFalse()->and(Pay::refunds())->toBe([['patient_no_show', 'requested', 5000, 0, 0]]);
    });

    it('stands on the page of finance as what it is, and leaves with one yes', function (): void {
        Back::signIn($this->ben);
        $row = Back::page('/admin/money', 'admin/money/index')['waiting']['rows'][0];
        expect($row)->toMatchArray(['asks' => 'no_show', 'amountTaka' => 5000, 'askedBy' => 'Ann Office']);

        ($this->answer)($this->booking, true);
        expect(Pay::refunds())->toBe([['patient_no_show', 'approved', 5000, 0, 5000]])->and($this->booking->refresh()->refund_settled_at)->not->toBeNull()
            ->and(Refund::query()->sole()->only(['requested_by', 'approved_by']))->toBe(['requested_by' => $this->ann->id, 'approved_by' => $this->ben->id]);
    });

    it('is not agreed to by whoever overruled', function (): void {
        expect(Pay::problem(fn () => ($this->answer)($this->booking, true, $this->ann))->problem)->toBe('second_person_same');
    });

    it('leaves nothing with a no: the rule kept it all', function (): void {
        ($this->answer)($this->booking, false);
        expect(Pay::refunds())->toBe([['patient_no_show', 'rejected', 5000, 0, 0]])->and($this->booking->refresh()->refund_settled_at)->not->toBeNull();
    });

    it('needs the right of whoever overruled still to stand', function (): void {
        DB::table('user_roles')->where('user_id', $this->ann->id)->update(['revoked_at' => now()]);
        app(PermissionSet::class)->flush();
        expect(Pay::problem(fn () => ($this->answer)($this->booking, true))->problem)->toBe('asker_may_not');
    });

    it('follows a second look while it waits: the yes counts for the share of now', function (int $bp, array $left): void {
        N::overrule($this->ben, $this->booking, 'patient', $bp, 'The first look was wrong.');
        ($this->answer)($this->booking, true, $this->ann);
        expect(Pay::refunds())->toBe([$left])->and($this->booking->refresh()->refund_settled_at)->not->toBeNull();
    })->with(['half' => [5000, ['patient_no_show', 'approved', 2500, 0, 2500]], 'nothing' => [0, ['patient_no_show', 'rejected', 5000, 0, 0]]]);
});

it('gives the own side the share of the rule when the tie began after the overrule', function (): void {
    $booking = ($this->missed)(500);
    N::overrule($this->ann, $booking, 'patient', 10000);
    Pay::samePhone($this->ann, $this->user);
    expect(($this->settle)($booking))->toBeTrue()->and(Pay::refunds())->toBe([])
        ->and((array) DB::table('audit_logs')->where('action', 'booking.refund_cut')->sole(['reason']))->toBe(['reason' => 'own_money']);
});
