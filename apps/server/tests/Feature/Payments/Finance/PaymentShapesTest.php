<?php

declare(strict_types=1);

use App\Modules\Payments\Actions\Refunds\RefundByHand;
use App\Modules\Payments\Support\HandRefund;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PerkFixtures as Perks;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * One payment as finance reads it, for each way to pay. The page of a payment with a part from the wallet was white on 2 Jan 2027: its line is
 * below zero. The browser test shows the page with the lines of the same file, so that neither side can think of another shape.
 */

it('sends the lines the page test is made with', function (string $name, int $walletTaka, ?string $code, int $dueTaka): void {
    /** @var array<string, list<array{kind: string, taka: int}>> $shapes */
    $shapes = json_decode((string) file_get_contents(base_path('tests/Fixtures/payment-lines.json')), true, flags: JSON_THROW_ON_ERROR);
    Pay::boot();
    $finance = OfficeFixtures::office(['FIN'], 'Ann Office');
    [$user, $person] = BookingFixtures::signedUp();
    $doctor = CalendarFixtures::doctor();
    $booking = Pay::booked($user, $person->id, BookingFixtures::slot($doctor, '2027-01-17 09:00'));
    Perks::coupon();
    $walletTaka === 0 || Pay::wallet($user->id, $walletTaka);
    $dueTaka === 0 || Pay::due(Pay::booked($user, $person->id, BookingFixtures::slot($doctor, '2027-01-18 09:00')), $dueTaka);
    $asked = array_sum(array_column($shapes[$name], 'taka'));
    $payment = Perks::paid($user, $booking->id, $asked, $code, useWallet: $walletTaka > 0);
    Back::signIn($finance);
    $open = fn (): array => Back::page("/admin/money/payments/{$payment->id}", 'admin/money/payment');

    expect($open()['lines'])->toBe($shapes[$name])->and($open()['payment']['amountTaka'])->toBe($asked);

    // Two parts go back by hand, and it can still be opened.
    foreach ([100, 50] as $taka) {
        app()->forgetScopedInstances();
        app(RefundByHand::class)->handle($finance, new HandRefund($payment->checkout_id, 'complaint', 'The line broke down twice.', $taka, true, $open()['handRefund']['leftTaka']));
        Pay::commitChecks();
    }
    expect($open()['refunds'])->toHaveCount(2)->and($open()['lines'])->toBe($shapes[$name])->and(min(array_column($open()['refunds'], 'amountTaka')))->toBeGreaterThanOrEqual(0);
})->with([
    'by the bank' => ['bank', 0, null, 0],
    'a part from the wallet' => ['wallet_and_bank', 300, null, 0],
    'with a code' => ['coupon', 0, 'WELCOME50', 0],
    'with an open amount of before' => ['open_amount', 0, null, 100],
    'all of it together' => ['all_of_it', 300, 'WELCOME50', 100],
]);
