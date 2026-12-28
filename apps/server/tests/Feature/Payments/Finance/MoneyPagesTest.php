<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Actions\Refunds\RefundByHand;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Gateway\PracticeRefund;
use App\Modules\Payments\Http\Support\WaitingRows;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\RefundRequest;
use App\Modules\Payments\Support\HandRefund;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * What finance sees (plan-WP-13, "Routes", decisions 15, 24 to 27 and 44): the first page, the payments, one payment and the refunds. A
 * request that needs a second person stands there until it is answered; what a patient wrote stands in no list.
 */

const PAY13_ILLNESS = 'I had a fever and the doctor did not answer.';

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->ann, $this->ben] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Ben Office')];
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->booked = fn (string $at = '2027-01-17 09:00'): Booking => Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, $at));
    $this->risky = function (?Booking $booking = null, int $feeTaka = 500): Payment {
        $booking ??= ($this->booked)();
        DB::table('bookings')->where('id', $booking->id)->update(['fee_taka' => $feeTaka]);
        $id = (string) Pay::start($this->user, $booking->id, shown: $feeTaka)->paymentId;
        Pay::press($id, PracticeButton::Risky);

        return Pay::check($id);
    };
    /** Above the sum of one person: it waits for a second one. */
    $this->asked = function (User $by, string $at = '2027-01-17 09:00'): Payment {
        $booking = ($this->booked)($at);
        DB::table('bookings')->where('id', $booking->id)->update(['fee_taka' => 3000]);
        $payment = Pay::paid($this->user, $booking->id, shown: 3000);
        app()->forgetScopedInstances();
        app(RefundByHand::class)->handle($by, new HandRefund($payment->checkout_id, 'complaint', 'The line broke down.', null, true, 3000));

        return $payment;
    };
    /** Cancelled by the patient; the refund is decided and not sent. */
    $this->cancelled = function (string $at = '2027-01-17 09:00'): Refund {
        $booking = ($this->booked)($at);
        Pay::paid($this->user, $booking->id);
        MyBookingFixtures::cancel($this->user, $booking->id, 10000, 'original_method');
        app()->forgetScopedInstances();
        app(SettleBookingDebts::class)->handle($booking->id);

        return Refund::query()->where('booking_id', $booking->id)->sole();
    };
    $this->request = fn (Payment $payment): RefundRequest => RefundRequest::factory()->create(['checkout_id' => $payment->checkout_id, 'reason' => PAY13_ILLNESS]);
    $this->home = fn (): array => Back::page('/admin/money', 'admin/money/index');
    $this->payments = fn (string $query = ''): array => Back::page("/admin/money/payments{$query}", 'admin/money/payments');
    $this->payment = fn (Payment $payment): array => Back::page("/admin/money/payments/{$payment->id}", 'admin/money/payment');
    $this->refunds = fn (string $query = ''): array => Back::page("/admin/money/refunds{$query}", 'admin/money/refunds');
    Back::signIn($this->ann);
});

describe('the first page', function (): void {
    it('is empty and says so', function (): void {
        expect(($this->home)())->toMatchArray(['owedTaka' => 0, 'heldCount' => 0, 'waitingCount' => 0, 'stuckCount' => 0, 'requestCount' => 0, 'differenceCount' => 0, 'differencesSince' => null,
            'waiting' => ['rows' => [], 'hasMore' => false]]);
    });

    it('counts what we owe and what stands still', function (): void {
        $refund = ($this->cancelled)();
        ($this->risky)(($this->booked)('2027-01-18 09:00'));
        ($this->request)(Pay::paid($this->user, ($this->booked)('2027-01-19 09:00')->id));
        Pay::set('refunds.retry_count', 1);
        Back::play(PracticeRefund::Refused, Payment::query()->findOrFail($refund->payment_id));
        $this->clock->advance('10 minutes');
        Back::send($refund->id);
        MoneyDifference::factory()->create(['found_at' => $this->clock->now()->subDays(2)]);
        $oldest = MoneyDifference::factory()->create(['found_at' => $this->clock->now()->subDays(9)])->found_at;
        // Solved, and one that is counted among the refunds: neither gives the number its age.
        MoneyDifference::factory()->create(['found_at' => $this->clock->now()->subDays(30), 'status' => 'gone']);
        MoneyDifference::factory()->create(['found_at' => $this->clock->now()->subDays(20), 'kind' => 'refund_unknown', 'refund_id' => $refund->id]);
        Back::signIn($this->ann);
        expect(($this->home)())->toMatchArray(['owedTaka' => 1000, 'heldCount' => 1, 'waitingCount' => 0, 'stuckCount' => 1, 'requestCount' => 1, 'differenceCount' => 2, 'differencesSince' => $oldest->toIso8601ZuluString()]);
    });

    it('shows no request whose sum it cannot find as one of 0 taka: it fails', function (): void {
        // RefundByHand gives every request a cause. This row has none, so its sum is not among the sums.
        Refund::factory()->create(['cause_ref' => null, 'requested_by' => $this->ann->id]);
        expect(fn () => app(WaitingRows::class)->list($this->ben))->toThrow(LogicException::class);
    });

    it('shows a refund that needs a second person for as long as nobody answers, to the one who asked without a button', function (): void {
        $payment = ($this->asked)($this->ann);
        $this->clock->advance('300 days');
        Back::due();
        Back::signIn($this->ann);
        $row = ($this->home)()['waiting']['rows'][0];
        expect($row)->toMatchArray(['asks' => 'refund', 'amountTaka' => 3000, 'weAlone' => true, 'askedBy' => 'Ann Office', 'note' => 'The line broke down.', 'endsAt' => null,
            'paymentUrl' => "/admin/money/payments/{$payment->id}", 'approveUrl' => null, 'refuseUrl' => null, 'whyNot' => 'asked_yourself']);

        Back::signIn($this->ben);
        $refund = Refund::query()->sole()->id;
        expect(($this->home)())->toMatchArray(['waitingCount' => 1])->and(($this->home)()['waiting']['rows'][0])
            ->toMatchArray(['approveUrl' => "/admin/money/refunds/{$refund}/approve", 'refuseUrl' => "/admin/money/refunds/{$refund}/refuse", 'whyNot' => null]);
    });

    it('has no button for the side of the money, and says why', function (): void {
        ($this->asked)($this->ann);
        Pay::samePhone($this->ben, BookingFixtures::caregiver($this->person, ['bookings']));
        Back::signIn($this->ben);
        expect(($this->home)()['waiting']['rows'][0])->toMatchArray(['approveUrl' => null, 'refuseUrl' => null, 'whyNot' => 'own_side']);
    });

    it('stands the oldest first, whatever it is, and leaves out what has run out', function (): void {
        $held = ($this->risky)(feeTaka: 3000);
        app(DecideHeldPayment::class)->release($this->ann, $held->id, 'The bank said it is fine.');
        $this->clock->advance('1 hour');
        ($this->asked)($this->ann, '2027-01-18 09:00');
        Back::signIn($this->ben);
        $approval = MoneyApproval::query()->sole()->id;
        expect(array_column(($this->home)()['waiting']['rows'], 'asks'))->toBe(['release', 'refund'])
            ->and(($this->home)()['waiting']['rows'][0])->toMatchArray(['amountTaka' => 3000, 'approveUrl' => "/admin/money/approvals/{$approval}/approve", 'weAlone' => null])
            ->and(($this->home)()['waiting']['rows'][0]['endsAt'])->not->toBeNull();
        $this->clock->advance('8 days');
        Back::signIn($this->ben);
        expect(array_column(($this->home)()['waiting']['rows'], 'asks'))->toBe(['refund'])->and(($this->home)()['waitingCount'])->toBe(1);
    });

    it('counts a paper that does not add up, which names neither a payment nor a refund', function (): void {
        MoneyDifference::factory()->create(['kind' => 'paper', 'payment_id' => null, 'invoice_id' => Invoice::factory()->create()->id, 'expected_paisa' => null, 'found_paisa' => null]);
        Back::signIn($this->ann);
        expect(($this->home)())->toMatchArray(['differenceCount' => 1, 'stuckCount' => 0])->and(($this->refunds)()['refunds']['data'])->toBe([]);
    });

    it('shows a change of a setting only to whoever may change settings', function (): void {
        MoneyApproval::factory()->create(['kind' => 'setting_value', 'payload' => ['key' => 'money.two_person_threshold_taka', 'value' => 5000], 'amount_taka' => 0]);
        expect(($this->home)()['waiting']['rows'])->toBe([]);
        Back::signIn(OfficeFixtures::office(['ADM', 'FIN'], 'Dora Office'));
        $row = ($this->home)()['waiting']['rows'][0];
        expect($row['asks'])->toBe('setting')->and($row['setting'])->toEndWith(': 5000')->and($row['amountTaka'])->toBeNull();
    });
});

describe('the payments', function (): void {
    it('go by 20, newest first, each once', function (): void {
        $made = [];
        foreach (range(1, 23) as $_) {
            $made[] = Payment::factory()->create()->id;
        }
        $first = ($this->payments)()['payments'];
        $rest = ($this->payments)('?cursor='.urlencode((string) $first['meta']['next_cursor']))['payments'];
        expect(array_column($first['data'], 'id'))->toHaveCount(20)->and([...array_column($first['data'], 'id'), ...array_column($rest['data'], 'id')])->toBe(array_reverse($made))
            ->and($rest['meta']['has_more'])->toBeFalse();
    });

    it('are found by state, by our number and by that of the bank', function (): void {
        $held = ($this->risky)();
        $paid = Pay::paid($this->user, ($this->booked)('2027-01-18 09:00')->id);
        $ids = fn (string $query): array => array_column(($this->payments)($query)['payments']['data'], 'id');
        expect($ids('?filter[status]=on_hold'))->toBe([$held->id])->and($ids("?filter[number]={$paid->tran_id}"))->toBe([$paid->id])
            ->and($ids("?filter[number]={$paid->gateway_bank_tran_id}"))->toBe([$paid->id])->and($ids('?filter[number]=nothing'))->toBe([])
            // Both together: the "or" of the number may not open the state again.
            ->and($ids("?filter[status]=on_hold&filter[number]={$paid->tran_id}"))->toBe([]);
    });

    it('leave out a state that does not exist', function (): void {
        OfficeFixtures::visit('/admin/money/payments?filter[status]=rich')->assertRedirect('/admin/money/payments');
    });
});

describe('one payment', function (): void {
    it('shows what it was for and what can go back, and no phone', function (): void {
        $payment = Pay::paid($this->user, ($this->booked)()->id);
        $page = ($this->payment)($payment);
        expect($page)->toMatchArray(['bankNumber' => $payment->gateway_bank_tran_id, 'payerName' => 'Rahima Begum', 'refunds' => [], 'papers' => [], 'waiting' => [], 'request' => null, 'held' => null])
            ->and(array_sum(array_column($page['lines'], 'taka')))->toBe(500)
            ->and($page['handRefund'])->toBe(['url' => '/admin/money/refunds', 'checkoutId' => $payment->checkout_id, 'leftTaka' => 500, 'dueTaka' => 0, 'canBeShared' => false, 'aloneUpToTaka' => 2000])
            ->and((string) json_encode($page))->not->toContain((string) $this->user->refresh()->phone_enc);
    });

    it('offers no refund by hand when nothing is left, or for the own side', function (): void {
        $refund = ($this->cancelled)();
        expect(($this->payment)(Payment::query()->findOrFail($refund->payment_id))['handRefund'])->toBeNull();
        $payment = Pay::paid($this->user, ($this->booked)('2027-01-18 09:00')->id);
        Pay::samePhone($this->ann, $this->user);
        Back::signIn($this->ann);
        expect(($this->payment)($payment)['handRefund'])->toBeNull();
    });

    it('that is risky says when it goes back by itself, and offers both ways', function (): void {
        $payment = ($this->risky)(feeTaka: 3000);
        expect(($this->payment)($payment)['held'])->toBe(['confirmedPaisa' => 300000, 'goesBackAt' => $payment->validated_at->addDay()->toIso8601ZuluString(),
            'releaseUrl' => "/admin/money/payments/{$payment->id}/release", 'refuseUrl' => "/admin/money/payments/{$payment->id}/refuse", 'releaseNeedsSecond' => true, 'refuseNeedsSecond' => false, 'whyNot' => null]);
        Pay::samePhone($this->ann, $this->user);
        Back::signIn($this->ann);
        expect(($this->payment)($payment)['held'])->toMatchArray(['releaseUrl' => null, 'refuseUrl' => null, 'whyNot' => 'own_side']);
    });

    it('of a wrong amount has no way but back, and no clock', function (): void {
        $id = (string) Pay::start($this->user, ($this->booked)()->id)->paymentId;
        Pay::press($id, PracticeButton::WrongAmount);
        $payment = Pay::check($id);
        expect(($this->payment)($payment)['held'])->toMatchArray(['goesBackAt' => null, 'releaseUrl' => null, 'refuseUrl' => "/admin/money/payments/{$payment->id}/refuse"]);
    });

    it('shows what waits about it and the words of the patient, to whoever may give refunds', function (): void {
        $payment = ($this->asked)($this->ann);
        $request = ($this->request)($payment);
        $page = ($this->payment)($payment);
        expect(array_column($page['waiting'], 'asks'))->toBe(['refund'])->and($page['request'])->toMatchArray(['reason' => PAY13_ILLNESS, 'answerUrl' => "/admin/money/refund-requests/{$request->id}/answer"])
            ->and($page['refunds'][0])->toMatchArray(['status' => 'requested', 'askedBy' => 'Ann Office']);
    });

    it('is a 404 when it is not there', function (): void {
        OfficeFixtures::visit('/admin/money/payments/'.Str::uuid7())->assertNotFound();
        OfficeFixtures::visit('/admin/money/payments/12')->assertNotFound();
    });
});

describe('the refunds', function (): void {
    it('stand with what needs a person first, and the ways on', function (): void {
        $refund = ($this->cancelled)();
        Pay::set('refunds.retry_count', 1);
        Back::play(PracticeRefund::Refused);
        $this->clock->advance('10 minutes');
        Back::send($refund->id);
        Back::signIn($this->ann);
        $parked = Refund::query()->where('status', 'approved')->sole()->id;
        $page = ($this->refunds)();
        expect($page['stuck']['rows'])->toHaveCount(1)->and($page['stuck']['rows'][0])->toMatchArray(['id' => $parked, 'stuck' => 'tries_over', 'toSendTaka' => 500,
            'againUrl' => "/admin/money/refunds/{$parked}/again", 'toWalletUrl' => "/admin/money/refunds/{$parked}/to-wallet", 'panelUrl' => null])
            ->and(array_column($page['refunds']['data'], 'status'))->toBe(['approved', 'failed'])
            ->and(array_column(($this->refunds)('?filter[status]=failed')['refunds']['data'], 'id'))->toBe([$refund->id]);
    });

    it('ask for the word of the panel when nobody knows, until somebody has said it', function (): void {
        $refund = ($this->cancelled)();
        Back::play(PracticeRefund::Cancelled);
        $this->clock->advance('10 minutes');
        Back::send($refund->id);
        $this->clock->advance('6 hours');
        Back::ask($refund->id);
        Back::signIn($this->ben);
        expect(($this->refunds)()['stuck']['rows'][0])->toMatchArray(['stuck' => 'unclear', 'bankNumber' => $refund->refresh()->gateway_refund_no, 'panelUrl' => "/admin/money/refunds/{$refund->id}/panel", 'againUrl' => null]);
        app(TellPanel::class)->ask($this->ann, $refund->id, false, 'Seen in the panel today.');
        $page = ($this->refunds)();
        expect($page['stuck']['rows'][0]['panelUrl'])->toBeNull()->and($page['waiting']['rows'][0])->toMatchArray(['asks' => 'not_arrived', 'amountTaka' => 500]);
    });

    it('never show the words of a patient but for the one request that is opened', function (): void {
        $payment = Pay::paid($this->user, ($this->booked)()->id);
        $request = ($this->request)($payment);
        $list = ($this->refunds)();
        expect((string) json_encode([$list, ($this->home)(), ($this->payments)()]))->not->toContain('fever')
            ->and($list['requests']['rows'][0])->toMatchArray(['id' => $request->id, 'paidTaka' => 500, 'byOffice' => false, 'openUrl' => "/admin/money/refunds?request={$request->id}"]);
        expect(($this->refunds)("?request={$request->id}")['request'])->toMatchArray(['reason' => PAY13_ILLNESS, 'paymentUrl' => "/admin/money/payments/{$payment->id}"]);
        DB::table('refund_requests')->where('id', $request->id)->update(['status' => 'answered', 'answer' => 'Please call us about it.']);
        expect(($this->refunds)("?request={$request->id}")['request'])->toBeNull()->and(($this->refunds)('?request='.Str::uuid7())['request'])->toBeNull()->and(($this->refunds)('?request[]=x')['request'])->toBeNull();
    });
});

it('is closed to everybody without the right', function (): void {
    foreach ([['OPS'], ['CE']] as $roles) {
        Back::signIn(OfficeFixtures::office($roles, 'Cem Office'));
        foreach (['', '/payments', '/payments/'.Str::uuid7(), '/refunds'] as $path) {
            expect(OfficeFixtures::visit("/admin/money{$path}")->status())->toBeIn([403, 404]);
        }
    }
});

it('asks the same number of questions for one row and for many', function (string $url): void {
    $questions = function () use ($url): int {
        OfficeFixtures::visit($url)->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        OfficeFixtures::visit($url)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    // One of everything.
    ($this->asked)($this->ben, '2027-01-17 09:00');
    ($this->request)(Payment::query()->sole());
    $refund = ($this->cancelled)('2027-01-18 09:00');
    app(DecideHeldPayment::class)->release($this->ben, ($this->risky)(($this->booked)('2027-01-19 09:00'), 3000)->id, 'The bank said it is fine.');
    Back::signIn($this->ann);
    $one = $questions();

    foreach (range(1, 4) as $more) {
        [$this->user, $this->person] = BookingFixtures::signedUp();
        ($this->request)(($this->asked)($this->ben, "2027-01-20 1{$more}:00"));
        ($this->cancelled)("2027-01-21 1{$more}:00");
        app(DecideHeldPayment::class)->release($this->ben, ($this->risky)(($this->booked)("2027-01-22 1{$more}:00"), 3000)->id, 'The bank said it is fine.');
    }
    Back::signIn($this->ann);
    expect($questions())->toBe($one)->and($refund->exists)->toBeTrue()->and(Checkout::query()->count())->toBe(15);
})->with(['/admin/money', '/admin/money/payments', '/admin/money/refunds']);
