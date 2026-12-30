<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PaymentPagesContract;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * The page before the bank (plan-WP-13 decisions 4 to 9, N11, N13), and its twin for the app. The sum it shows is the sum the press
 * takes, to the taka, or the press is refused; it says what runs already, and never whose payment that is.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
    $this->address = fn (?string $bookingId = null): string => "/app/people/{$this->person->id}/bookings/".($bookingId ?? $this->booking->id).'/pay';
    /** The page as this login sees it, checked against its contract. @return array<string, mixed> */
    $this->page = function (?User $viewer = null, ?string $bookingId = null): array {
        PeopleFixtures::web($viewer ?? $this->user);
        [$component, $props] = PeopleFixtures::page(($this->address)($bookingId));
        expect($component)->toBe('patient/payments/pay')->and(PaymentPagesContract::mismatches($component, $props))->toBe([]);

        return $props;
    };
    $this->press = fn (int $total, bool $useWallet = false, bool $instead = false): TestResponse => PeopleFixtures::form('post', ($this->address)(),
        ['use_wallet' => $useWallet, 'total' => $total, 'instead' => $instead], ($this->address)());
    $this->mobile = function (?User $user = null, ?string $bookingId = null): TestResponse {
        $headers = PeopleFixtures::app($user ?? $this->user);

        return PeopleFixtures::api('get', '/api/v1/bookings/'.($bookingId ?? $this->booking->id).'/pay', [], $headers);
    };
});

it('shows the sum with its lines, until when, and one way to pay when the wallet is empty', function (): void {
    $page = ($this->page)();

    expect($page['withoutWallet'])->toBe(['lines' => [['kind' => 'doctor_service', 'taka' => 500]], 'to_pay_taka' => 500])
        ->and($page['withWallet'])->toBeNull()->and($page['walletTaka'])->toBe(0)
        ->and($page['payBy'])->toBe($this->booking->pay_by->utc()->format('Y-m-d\TH:i:s\Z'))
        ->and($page['serverNow'])->toBe('2027-01-15T06:00:00.000Z')
        ->and([$page['barName'], $page['isPaidByAnother'], $page['running'], $page['runningUrl'], $page['stopUrl'], $page['isPractice']])->toBe([null, false, null, null, null, true])
        ->and($page['payUrl'])->toBe(($this->address)())->and($page['bookingUrl'])->toBe("/app/people/{$this->person->id}/bookings/{$this->booking->id}")
        ->and(Checkout::query()->count())->toBe(0);
});

it('shows exactly the sum that the press takes, both ways', function (Closure $before, int $without, ?int $with): void {
    $before->call($this);
    $page = ($this->page)();
    expect($page['withoutWallet']['to_pay_taka'])->toBe($without)->and($page['withWallet']['to_pay_taka'] ?? null)->toBe($with);
    foreach (array_filter([$page['withoutWallet'], $page['withWallet']]) as $quote) {
        expect(array_sum(array_column($quote['lines'], 'taka')))->toBe($quote['to_pay_taka']);
    }
    $app = ($this->mobile)()->assertOk()->json('data');
    expect([$app['without_wallet'], $app['with_wallet'], $app['wallet_taka']])->toBe([$page['withoutWallet'], $page['withWallet'], $page['walletTaka']]);

    // Without the wallet first; it leaves an attempt behind, and the page counts what that one holds.
    PeopleFixtures::web($this->user);
    ($this->press)($without)->assertStatus(409)->assertHeader('X-Inertia-Location');
    expect(($this->page)()['withWallet']['to_pay_taka'] ?? null)->toBe($with);
    if ($with !== null) {
        ($this->press)($with, useWallet: true)->assertSessionHasNoErrors()->assertStatus($with === 0 ? 303 : 409);
        expect(Pay::basket()[4])->toBe($with);
    }
})->with([
    'the fee alone' => [function (): void {}, 500, null],
    'a wallet that pays a part' => [fn () => Pay::wallet($this->user->id, 300), 500, 200],
    'a wallet that would leave less than the bank takes' => [fn () => Pay::wallet($this->user->id, 495), 500, 10],
    'a wallet that pays it all' => [fn () => Pay::wallet($this->user->id, 600), 500, 0],
    'an open due' => [fn () => Pay::due(Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00')), 40), 540, null],
    'a service charge on top' => [fn () => Pay::set('payments.money_model', 'pass_through'), 600, null],
    'a wallet that a running attempt holds' => [function (): void {
        Pay::wallet($this->user->id, 300);
        Pay::start($this->user, $this->booking->id, useWallet: true, shown: 200);
    }, 500, 200],
    'a money model that changed after the first try' => [function (): void {
        Pay::start($this->user, $this->booking->id);
        Pay::set('payments.money_model', 'pass_through');
    }, 500, null],
]);

it('is refused when the sum changed after it was shown, starts nothing, and shows the new sum', function (): void {
    Pay::wallet($this->user->id, 300);
    $shown = ($this->page)()['withWallet']['to_pay_taka'];
    Pay::wallet($this->user->id, 50);

    ($this->press)($shown, useWallet: true)->assertStatus(303);
    $problem = session('inertia.flash_data')['payment_problem'];
    expect($problem['code'])->toBe('price_changed')->and(Checkout::query()->count())->toBe(0)
        ->and(($this->page)()['withWallet'])->toBe($problem['facts']['quote'])->and($problem['facts']['quote']['to_pay_taka'])->toBe(150);
});

it('says that somebody else is paying now, and never who', function (): void {
    Pay::start($this->user, $this->booking->id);
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
    $page = ($this->page)($caregiver);
    $text = (string) json_encode([$page, ($this->mobile)($caregiver)->assertOk()->json()]);

    expect($page['isPaidByAnother'])->toBeTrue()->and($page['running'])->toBeNull()->and($page['runningUrl'])->toBeNull()->and($page['stopUrl'])->toBeNull()
        ->and($page['barName'])->toBe($this->person->display_name)
        ->and($text)->not->toContain($this->user->id)->not->toContain(Payment::query()->sole()->id)->not->toContain(Checkout::query()->sole()->id);
});

it('keeps "use my wallet" as the running payment has it, for its own payer only', function (bool $useWallet, int $toPay): void {
    Pay::wallet($this->user->id, 300);
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
    Pay::wallet($caregiver->id, 100);
    expect(($this->page)()['usesWallet'])->toBeFalse();
    $started = Pay::start($this->user, $this->booking->id, useWallet: $useWallet, shown: $toPay);

    expect(($this->page)()['usesWallet'])->toBe($useWallet)
        ->and(($this->mobile)()->assertOk()->json('data.uses_wallet'))->toBe($useWallet)
        ->and(($this->page)($caregiver)['usesWallet'])->toBeFalse();
    PeopleFixtures::web($this->user);
    PeopleFixtures::form('post', "/app/payments/{$started->checkoutId}/stop", from: ($this->address)())->assertStatus(303);
    expect(($this->page)()['usesWallet'])->toBeFalse();
})->with(['with the wallet' => [true, 200], 'without it' => [false, 500]]);

it('leads back to the own payment that runs, or stops it', function (): void {
    $started = Pay::start($this->user, $this->booking->id);
    $page = ($this->page)();
    expect([$page['running'], $page['runningUrl'], $page['stopUrl']])->toBe(['this', "/app/payments/{$started->paymentId}/wait", "/app/payments/{$started->checkoutId}/stop"])
        ->and($page['isPaidByAnother'])->toBeFalse();

    PeopleFixtures::form('post', $page['stopUrl'], from: ($this->address)())->assertStatus(303);
    expect(($this->page)()['running'])->toBeNull();
});

describe('an open due in another payment (N11)', function (): void {
    beforeEach(function (): void {
        $this->other = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        Pay::due($this->other, 100);
        $this->started = Pay::start($this->user, $this->other->id, shown: 600);
    });

    it('leads to that payment, or stops it', function (): void {
        $page = ($this->page)();
        expect([$page['running'], $page['runningUrl'], $page['stopUrl']])->toBe(['due', ($this->address)($this->other->id), "/app/payments/{$this->started->checkoutId}/stop"])
            ->and($page['withoutWallet']['to_pay_taka'])->toBe(600);
        PeopleFixtures::form('post', $page['stopUrl'], from: ($this->address)())->assertStatus(303);
        expect(($this->page)()['running'])->toBeNull();
    });

    it('is said without an address to somebody who may not see that booking', function (): void {
        $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
        MyBookingFixtures::hide($this->other, $caregiver);
        $page = ($this->page)($caregiver);
        $text = (string) json_encode([$page, ($this->mobile)($caregiver)->assertOk()->json()]);

        expect([$page['running'], $page['runningUrl'], $page['stopUrl']])->toBe(['due', null, null])
            ->and($text)->not->toContain($this->other->id)->not->toContain($this->started->checkoutId)->not->toContain((string) $this->started->paymentId);
    });

    it('is not in the way any more when the time of that booking is over', function (): void {
        $this->clock->set($this->other->pay_by->addSecond());
        $next = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-19 09:00'));
        $page = ($this->page)(bookingId: $next->id);
        expect($page['running'])->toBeNull()->and($page['withoutWallet']['to_pay_taka'])->toBe(600);
        Pay::start($this->user, $next->id, shown: 600);
    });
});

it('has no address to pay while paying is paused, and still shows the sum', function (): void {
    Pay::set('payments.enabled', false);
    $page = ($this->page)();
    expect($page['payUrl'])->toBeNull()->and($page['withoutWallet']['to_pay_taka'])->toBe(500)
        ->and(($this->mobile)()->assertOk()->json('data.is_open'))->toBeFalse();
});

it('leads to the booking once it is paid or over: the button "back" never shows a payment that could be made again', function (bool $isPaid): void {
    $isPaid ? Pay::paid($this->user, $this->booking->id) : Pay::runOut($this->clock, $this->booking);
    PeopleFixtures::web($this->user);

    PeopleFixtures::visit(($this->address)())->assertStatus(303)->assertRedirect("/app/people/{$this->person->id}/bookings/{$this->booking->id}");
    ($this->mobile)()->assertConflict()->assertJsonPath('code', 'nothing_to_pay');
})->with(['paid' => true, 'run out' => false]);

it('is the 404 of an unknown booking for a stranger, for another person of the family, without the scope payments, and when it is hidden', function (): void {
    $child = BookingFixtures::child($this->person);
    PeopleFixtures::sync($this->person);
    [$stranger, $theirs] = BookingFixtures::signedUp();
    $withoutPayments = BookingFixtures::caregiver($this->person, ['bookings']);
    $kept = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
    MyBookingFixtures::hide($this->booking, $kept);
    $unknown = (string) Str::uuid7();

    foreach ([[$stranger, $this->person->id, $this->booking->id], [$stranger, $theirs->id, $this->booking->id], [$this->user, $child->id, $this->booking->id],
        [$withoutPayments, $this->person->id, $this->booking->id], [$kept, $this->person->id, $this->booking->id], [$this->user, $this->person->id, $unknown]] as [$who, $personId, $bookingId]) {
        PeopleFixtures::web($who);
        PeopleFixtures::visit("/app/people/{$personId}/bookings/{$bookingId}/pay")->assertNotFound();
    }
    $answers = array_map(fn (array $one): array => array_diff_key(($this->mobile)(...$one)->assertNotFound()->json(), ['request_id' => 1, 'instance' => 1]),
        [[$stranger], [$withoutPayments], [$kept], [$this->user, $unknown]]);
    expect(array_unique($answers, SORT_REGULAR))->toHaveCount(1);
});

it('answers the app as openapi.yaml says', function (): void {
    Pay::wallet($this->user->id, 300);
    OpenApiAnswer::assertMatches('/bookings/{booking}/pay', 'get', ($this->mobile)()->assertOk());
    Pay::start($this->user, $this->booking->id);
    $answer = ($this->mobile)()->assertOk();
    OpenApiAnswer::assertMatches('/bookings/{booking}/pay', 'get', $answer);
    expect($answer->json('data.running'))->toBe('this')->and($answer->json('data.running_payment_id'))->toBe(Payment::query()->sole()->id)
        ->and($answer->headers->get('Cache-Control'))->toContain('no-store');
});

it('changes nothing by being looked at', function (): void {
    Pay::start($this->user, $this->booking->id);
    $before = [Pay::balances(), Checkout::query()->sole()->getAttributes(), DB::table('audit_logs')->where('action', 'like', 'payment.%')->count()];
    ($this->page)();
    ($this->mobile)()->assertOk();
    expect([Pay::balances(), Checkout::query()->sole()->getAttributes(), DB::table('audit_logs')->where('action', 'like', 'payment.%')->count()])->toBe($before)
        ->and(Checkout::query()->sole()->status)->toBe(CheckoutStatus::AwaitingPayment->value);
});
