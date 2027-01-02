<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Actions\Wallet\AdjustWallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * The approver reads the money and never who paid it (spec/03 RL-12 and M08, plan-WP-24): sums, numbers, days and states. The server leaves
 * the rest out, so these tests read what it sent and not what the page shows.
 */

beforeEach(function (): void {
    Pay::boot();
    [$this->finance, $this->approver] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['APR'], 'Ben Office')];
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $booked = fn (string $at): Booking => Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, $at));

    // One payment with a refund, one that became dearer and left a due, and a gift that waits for a second person.
    $cancelled = $booked('2027-01-17 09:00');
    Pay::paid($this->user, $cancelled->id);
    MyBookingFixtures::cancel($this->user, $cancelled->id, 10000, 'original_method');
    app()->forgetScopedInstances();
    app(SettleBookingDebts::class)->handle($cancelled->id);
    $passed = $booked('2027-01-18 09:00');
    $this->payment = Pay::paid($this->user, $passed->id);
    $this->due = Pay::pass($passed->refresh(), 700);
    app()->forgetScopedInstances();
    app(AdjustWallet::class)->handle($this->finance, $this->user->id, 'up', 3000, 'The call broke down twice.');
    Pay::commitChecks();

    $this->open = function (User $who, string $url, string $component): array {
        Back::signIn($who);

        return Back::page($url, $component);
    };
});

it('gets every page of the money it may open without the payer, the patient or the doctor', function (string $url, string $component): void {
    $page = ($this->open)($this->approver, str_replace('{payment}', $this->payment->id, $url), $component);
    $words = (string) json_encode($page, JSON_UNESCAPED_UNICODE);

    expect(DB::table('doctors')->where('id', $this->doctor)->value('full_name'))->toBeString();
    foreach ([
        'Rahima', $this->user->id, $this->person->id, $this->doctor, substr((string) $this->user->phone, -9),
        (string) DB::table('doctors')->where('id', $this->doctor)->value('full_name'),
    ] as $who) {
        expect($words)->not->toContain($who);
    }
})->with([
    ['/admin/money', 'admin/money/index'],
    ['/admin/money/payments', 'admin/money/payments'],
    ['/admin/money/payments/{payment}', 'admin/money/payment'],
    ['/admin/money/dues', 'admin/money/dues'],
    ['/admin/money/ledger', 'admin/money/ledger'],
    ['/admin/money/papers', 'admin/money/papers'],
]);

it('reads one payment by its sum, numbers, day and state, and of each line only what kind it is', function (): void {
    $page = ($this->open)($this->approver, "/admin/money/payments/{$this->payment->id}", 'admin/money/payment');

    expect($page)->not->toHaveKey('payerName')
        ->and($page['wallet'])->toBeNull()
        ->and($page['payment'])->toMatchArray(['id' => $this->payment->id, 'status' => 'paid', 'amountTaka' => 500, 'tranId' => $this->payment->tran_id])
        ->and($page['bankNumber'])->toBe($this->payment->gateway_bank_tran_id)
        ->and($page['lines'])->not->toBeEmpty();
    foreach ($page['lines'] as $line) {
        expect(array_keys($line))->toBe(['kind', 'taka']);
    }
});

it('reads the dues by their sums, days and states, and hears nothing of the own family either', function (): void {
    Pay::samePhone($this->approver, $this->user);
    [$row] = ($this->open)($this->approver, '/admin/money/dues', 'admin/money/dues')['dues']['data'];

    expect($row)->not->toHaveKey('payerName')
        ->and($row)->toMatchArray(['id' => $this->due->id, 'status' => 'open', 'taka' => 200, 'waiveUrl' => null, 'whyNot' => null]);
});

it('leaves the name where somebody works with it, also when that person is an approver too', function (array $roles): void {
    $staff = OfficeFixtures::office($roles, 'Cem Office');
    $page = ($this->open)($staff, "/admin/money/payments/{$this->payment->id}", 'admin/money/payment');

    expect($page['payerName'])->toBe('Rahima Begum')->and($page['wallet'])->toHaveKey('freeTaka')
        ->and(($this->open)($staff, '/admin/money/dues', 'admin/money/dues')['dues']['data'][0]['payerName'])->toBe('Rahima Begum');
})->with([[['FIN']], [['ADM']], [['FIN', 'APR']]]);

it('leaves the name of whoever owes to operations, which calls them', function (): void {
    $staff = OfficeFixtures::office(['OPS'], 'Dia Office');

    expect(($this->open)($staff, '/admin/money/dues', 'admin/money/dues')['dues']['data'][0]['payerName'])->toBe('Rahima Begum');
});
