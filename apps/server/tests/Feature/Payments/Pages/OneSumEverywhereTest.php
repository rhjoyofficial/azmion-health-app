<?php

declare(strict_types=1);

use App\Core\DataRights\ExportBundle;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Contracts\MoneyBack;
use App\Modules\Booking\DataRights\BookingSection;
use App\Modules\Booking\Http\Support\BookingParts;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Payments\Actions\Refunds\OpenRefund;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Contracts\BookingDebts;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\ConsultMoneyReader;
use App\Modules\Payments\Support\ConsultRefund;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * One sum for the money that goes back. The page of the payment, the page of the booking, the page of the office and the app read the
 * rows of `refunds`, so all of them say the same after each story, and none promises a sum that somebody may still refuse.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    [$this->ann, $this->ben] = [OfficeFixtures::office(['OPS', 'FIN'], 'Ann Office'), OfficeFixtures::office(['OPS', 'FIN'], 'Ben Office')];
    $this->sold = function (int $feeTaka = 500): Booking {
        $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
        DB::table('bookings')->where('id', $booking->id)->update(['fee_taka' => $feeTaka]);
        Pay::paid($this->user, $booking->id, shown: $feeTaka);

        return $booking->refresh();
    };
    $this->settle = fn (Booking $booking): bool => app(SettleBookingDebts::class)->handle($booking->id);
    $this->cancel = function (Booking $booking, int $shareBp = 10_000, ?string $to = 'original_method'): void {
        app()->forgetScopedInstances();
        MyBookingFixtures::cancel($this->user, $booking->id, $shareBp, $to);
    };
    $this->officeCancel = function (Booking $booking): void {
        app()->forgetScopedInstances();
        app(CancelBooking::class)->handle($booking->id, CancelBy::office($this->ann, true, null, 'The patient called.', MyBookingFixtures::version($booking->id)));
        app()->forgetScopedInstances();
    };
    /** Given by hand while the consult still stands; the doctor keeps their part. */
    $this->byHand = function (Booking $booking, int $taka): void {
        DB::transaction(function () use ($booking, $taka): void {
            $money = app(ConsultMoneyReader::class)->lock(app(BookingDebts::class)->lock($booking->id));
            app(OpenRefund::class)->forConsult(new ConsultRefund($booking->id, 'refund_by_hand', $id = (string) Str::uuid7(), 'complaint', $id, $taka, $taka, 0,
                weAlone: true, bp: 10_000, toCard: true, requestedBy: $this->ann->id, approvedBy: $this->ben->id, needsSecond: true), $money);
        });
    };
    $this->twice = function (): Booking {
        $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
        $id = (string) Pay::start($this->user, $booking->id)->paymentId;
        Pay::press($id, PracticeButton::Twice);
        Pay::check($id);

        return $booking->refresh();
    };
    /** @return array{0: int, 1: int} what `refunds` gives back for this booking, and what closed a due of it */
    $this->given = fn (Booking $booking): array => [(int) Refund::query()->where('booking_id', $booking->id)->whereIn('status', ['approved', 'succeeded'])->sum('amount_taka'),
        (int) DB::table('patient_dues')->where('booking_id', $booking->id)->sum('netted_taka')];
    /** What the four places say. @return array<string, mixed> */
    $this->said = function (Booking $booking): array {
        PeopleFixtures::web($this->user);
        $payment = PeopleFixtures::page('/app/payments/'.Checkout::query()->where('purpose_id', $booking->id)->sole()->id)[1];
        $own = PeopleFixtures::page("/app/people/{$this->person->id}/bookings/{$booking->id}")[1]['own']['refund'];
        $app = PeopleFixtures::api('get', "/api/v1/bookings/{$booking->id}", [], PeopleFixtures::app($this->user))->assertOk()->json('data');
        OfficeFixtures::signIn($this->ann);
        $office = OfficeFixtures::props("/admin/bookings/{$booking->id}")['refund'];
        expect(BookingPagesContract::typeMismatches('RefundLine', $own))->toBe([])->and($office)->toBe($own)
            ->and([$app['refund_taka'], $app['refund_state']])->toBe([$own['taka'], $own['state']])
            ->and($payment['payment']['backTaka'])->toBe($own['taka'] ?? 0)
            ->and(array_sum(array_column($payment['refunds'], 'nettedTaka')))->toBe($own['nettedTaka']);
        // The copy of the data says it too.
        $bundle = new ExportBundle;
        app(BookingSection::class)->export($this->person->id, $bundle);
        $copy = collect($bundle->sections()[BookingSection::KEY]['lines'])->firstWhere('label', 'booking_refund')['parts'];
        $state = ['word' => "booking_refund_state.{$own['state']}"];
        expect(array_slice($copy, 0, $own['taka'] === null ? 1 : 2))->toBe($own['taka'] === null ? [$state] : ["৳{$own['taka']}", $state]);

        return array_intersect_key($own, ['state' => 1, 'taka' => 1, 'walletTaka' => 1, 'nettedTaka' => 1]);
    };
});

afterEach(function (): void {
    Pay::commitChecks();
});

it('says the same in all four places', function (Closure $story, string $state, ?int $taka, int $wallet, int $netted): void {
    $booking = $story->call($this);

    expect(($this->said)($booking))->toBe(['state' => $state, 'taka' => $taka, 'walletTaka' => $wallet, 'nettedTaka' => $netted]);
})->with([
    'cancelled a moment ago' => [function (): Booking {
        ($this->cancel)($booking = ($this->sold)());

        return $booking;
    }, 'not_yet', null, 0, 0],
    'all of it, not sent yet' => [function (): Booking {
        ($this->cancel)($booking = ($this->sold)());
        ($this->settle)($booking);

        return $booking;
    }, 'on_its_way', 500, 0, 0],
    'half of it' => [function (): Booking {
        $booking = ($this->sold)();
        $this->clock->set('2027-01-16 17:00:00');
        ($this->cancel)($booking, 5000);
        ($this->settle)($booking);

        return $booking;
    }, 'on_its_way', 250, 0, 0],
    'nothing of it' => [function (): Booking {
        $booking = ($this->sold)();
        $this->clock->set('2027-01-17 00:00:00');
        ($this->cancel)($booking, 0, null);
        ($this->settle)($booking);

        return $booking;
    }, 'nothing', 0, 0, 0],
    'into the wallet, at once' => [function (): Booking {
        ($this->cancel)($booking = ($this->sold)(), to: 'wallet');
        ($this->settle)($booking);

        return $booking;
    }, 'given_back', 500, 500, 0],
    'an open due was closed with a part of it' => [function (): Booking {
        $booking = ($this->sold)();
        Pay::due($booking, 40);
        ($this->cancel)($booking);
        ($this->settle)($booking);

        return $booking;
    }, 'on_its_way', 500, 0, 40],
    'the office gave more, and a second person has to agree' => [function (): Booking {
        $booking = ($this->sold)(5000);
        $this->clock->set('2027-01-16 17:00:00');
        ($this->officeCancel)($booking);
        ($this->settle)($booking);

        return $booking;
    }, 'second_person', null, 0, 0],
    'the second person said no' => [function (): Booking {
        $booking = ($this->sold)(5000);
        $this->clock->set('2027-01-16 17:00:00');
        ($this->officeCancel)($booking);
        ($this->settle)($booking);
        app(SettleBookingDebts::class)->decide($booking->id, $this->ben, false, Pay::waitingRow($booking->id));

        return $booking;
    }, 'on_its_way', 2500, 0, 0],
    'asked again with another sum, and the second person still has to agree' => [function (): Booking {
        $booking = ($this->sold)(5000);
        $this->clock->set('2027-01-16 17:00:00');
        ($this->officeCancel)($booking);
        ($this->settle)($booking);
        $first = Refund::query()->sole();
        $first->forceFill(['status' => 'rejected', 'to_send_taka' => 0])->save();
        $first->replicate()->forceFill(['status' => 'requested', 'amount_taka' => 4000, 'cash_taka' => 4000, 'from_payment_taka' => 4000, 'to_send_taka' => 4000])->save();

        return $booking;
    }, 'second_person', null, 0, 0],
    'the second person agreed' => [function (): Booking {
        $booking = ($this->sold)(5000);
        $this->clock->set('2027-01-16 17:00:00');
        ($this->officeCancel)($booking);
        ($this->settle)($booking);
        app(SettleBookingDebts::class)->decide($booking->id, $this->ben, true, Pay::waitingRow($booking->id));

        return $booking;
    }, 'on_its_way', 5000, 0, 0],
    'cut to the rule for the own side' => [function (): Booking {
        $booking = ($this->sold)();
        $this->clock->set('2027-01-16 17:00:00');
        ($this->officeCancel)($booking);
        Pay::samePhone($this->ann, BookingFixtures::caregiver($this->person, ['bookings']));
        ($this->settle)($booking);

        return $booking;
    }, 'on_its_way', 250, 0, 0],
    'the patient took the wallet instead' => [function (): Booking {
        ($this->cancel)($booking = ($this->sold)());
        ($this->settle)($booking);
        DB::transaction(fn (): Refund => app(OpenRefund::class)->follow(Refund::query()->sole(), intoWallet: true));

        return $booking;
    }, 'given_back', 500, 500, 0],
    'it failed at the bank and was tried again' => [function (): Booking {
        ($this->cancel)($booking = ($this->sold)());
        ($this->settle)($booking);
        $first = Refund::query()->sole();
        $first->forceFill(['status' => 'initiated', 'gateway_refund_no' => 'R1'])->save();
        $first->forceFill(['status' => 'failed', 'to_send_taka' => 0])->save();
        DB::transaction(fn (): Refund => app(OpenRefund::class)->follow($first->refresh(), intoWallet: false));

        return $booking;
    }, 'on_its_way', 500, 0, 0],
]);

it('says given back only when all of it has arrived', function (): void {
    ($this->cancel)($booking = ($this->sold)());
    ($this->settle)($booking);
    $refund = Refund::query()->sole();
    $refund->forceFill(['status' => 'initiated', 'gateway_refund_no' => 'R1'])->save();
    expect(($this->said)($booking)['state'])->toBe('on_its_way');
    $refund->forceFill(['status' => 'succeeded', 'to_send_taka' => 0, 'completed_at' => $this->clock->now()])->save();
    expect(($this->said)($booking)['state'])->toBe('given_back');
});

it('shows before the button exactly what comes after it', function (Closure $before, int $shareBp, string $at): void {
    $booking = ($this->sold)();
    $before->call($this, $booking);
    $this->clock->set($at);
    app()->forgetScopedInstances();
    $offer = app(BookingParts::class)->cancelOffer($this->user, $booking->refresh());
    PeopleFixtures::web($this->user);
    $app = PeopleFixtures::api('get', "/api/v1/bookings/{$booking->id}", [], PeopleFixtures::app($this->user))->assertOk()->json('data');
    expect($offer['shareBp'])->toBe($shareBp)->and($app['cancel_taka'])->toBe($offer['shareTaka']);

    ($this->cancel)($booking, $shareBp, $offer['asksRefundTo'] ? 'original_method' : null);
    ($this->settle)($booking);
    $came = app(MoneyBack::class)->of([$booking->id])[$booking->id] ?? null;
    expect([$offer['shareTaka'], $offer['dueTaka']])->toBe([$came->backTaka ?? 0, $came->nettedTaka ?? 0]);
})->with([
    'all' => [fn (Booking $booking) => null, 10_000, '2027-01-15 06:10:00'],
    'half' => [fn (Booking $booking) => null, 5000, '2027-01-16 17:00:00'],
    'nothing' => [fn (Booking $booking) => null, 0, '2027-01-17 00:00:00'],
    'a due taken off' => [fn (Booking $booking) => Pay::due($booking, 40), 10_000, '2027-01-15 06:10:00'],
    'half, and a due' => [fn (Booking $booking) => Pay::due($booking, 40), 5000, '2027-01-16 17:00:00'],
    'a due above what comes back' => [fn (Booking $booking) => Pay::due($booking, 600), 5000, '2027-01-16 17:00:00'],
]);

it('offers what the cancel then gives, whatever was paid and given back before', function (Closure $story, int $shareBp, int $back, int $due): void {
    $booking = $story->call($this)->refresh();
    if ($shareBp === 5000) {
        $this->clock->set('2027-01-16 17:00:00');
    }
    app()->forgetScopedInstances();
    $before = ($this->given)($booking);
    $offer = app(BookingParts::class)->cancelOffer($this->user, $booking);
    expect([$offer['shareBp'], $offer['shareTaka'], $offer['dueTaka']])->toBe([$shareBp, $back, $due]);

    ($this->cancel)($booking, $shareBp, $offer['asksRefundTo'] ? 'original_method' : null);
    expect(($this->settle)($booking))->toBeTrue();
    $after = ($this->given)($booking);
    expect([$after[0] - $before[0], $after[1] - $before[1]])->toBe([$back, $due]);
})->with([
    'half of an odd fee: half up' => [fn (): Booking => ($this->sold)(333), 5000, 167, 0],
    'paid by the wallet alone' => [function (): Booking {
        Pay::wallet($this->user->id, 500);
        $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
        Pay::start($this->user, $booking->id, useWallet: true, shown: 0);

        return $booking;
    }, 5000, 250, 0],
    'our charge lies in the basket' => [function (): Booking {
        Pay::set('payments.money_model', 'pass_through');
        $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
        Pay::paid($this->user, $booking->id, shown: 600);

        return $booking;
    }, 5000, 300, 0],
    'our charge, and an open due' => [function (): Booking {
        Pay::set('payments.money_model', 'pass_through');
        $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
        Pay::paid($this->user, $booking->id, shown: 600);
        Pay::due($booking, 40);

        return $booking;
    }, 5000, 300, 40],
    'a dearer doctor, the difference still open' => [function (): Booking {
        Pay::pass($booking = ($this->sold)(), feeTaka: 600);

        return $booking;
    }, 5000, 200, 100],
    'a dearer doctor, the difference paid in a second basket' => [function (): Booking {
        Pay::pass($booking = ($this->sold)(), feeTaka: 600);
        Pay::paid($this->user, Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'))->id, shown: 600);

        return $booking;
    }, 5000, 300, 0],
    'a part was given back by hand before' => [function (): Booking {
        $booking = ($this->sold)();
        ($this->byHand)($booking, 100);

        return $booking;
    }, 5000, 150, 0],
    'nearly all was given back by hand before' => [function (): Booking {
        $booking = ($this->sold)();
        ($this->byHand)($booking, 400);

        return $booking;
    }, 5000, 0, 0],
    'a part by hand, and then all of it' => [function (): Booking {
        $booking = ($this->sold)();
        ($this->byHand)($booking, 100);

        return $booking;
    }, 10_000, 400, 0],
    'the bank took it twice' => [fn (): Booking => ($this->twice)(), 5000, 250, 0],
]);

it('keeps money that came twice out of the booking: it goes back by itself, and the page of the payment names it', function (): void {
    $booking = ($this->twice)();
    expect(Pay::refunds())->toBe([['paid_twice', 'approved', 500, 0, 500]])->and(Refund::query()->sole()->booking_id)->toBeNull()
        ->and(app(MoneyBack::class)->of([$booking->id]))->toBe([]);

    PeopleFixtures::web($this->user);
    expect(PeopleFixtures::page("/app/people/{$this->person->id}/bookings/{$booking->id}")[1]['own']['refund'])->toBeNull()
        ->and(array_column(PeopleFixtures::page('/app/payments/'.Checkout::query()->sole()->id)[1]['refunds'], 'backTaka', 'reason'))->toBe(['paid_twice' => 500]);
    OfficeFixtures::signIn($this->ann);
    expect(OfficeFixtures::props("/admin/bookings/{$booking->id}")['refund'])->toBeNull();
});

it('asks as much for a page of bookings as for one, and reads from the index', function (): void {
    $money = app(MoneyBack::class);
    $ids = [($this->sold)()->id];
    $count = function (Closure $do): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $do();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $shares = static fn (array $of): array => array_fill_keys($of, ['feeTaka' => 500, 'bp' => 5000]);
    $of = $count(fn () => $money->of($ids));
    $offered = $count(fn () => $money->offered($shares($ids)));
    Pay::set('booking.max_unpaid', 3);
    foreach (['10:00', '11:00', '12:00'] as $hour) {
        $ids[] = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), "2027-01-17 {$hour}"))->id;
    }
    expect($count(fn () => $money->of($ids)))->toBe($of)->toBe(2)->and($count(fn () => $money->offered($shares($ids))))->toBe($offered);

    DB::enableQueryLog();
    DB::flushQueryLog();
    // Of one booking: in a table of a few rows a list of them is not worth an index.
    $money->of([$ids[0]]);
    $asked = DB::getQueryLog();
    DB::disableQueryLog();
    expect(IndexPlan::of($asked[0]['query'], $asked[0]['bindings']))->toContain('refunds_booking_id_index')
        ->and(IndexPlan::of($asked[1]['query'], $asked[1]['bindings']))->toContain('patient_dues_booking_index');
});
