<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Actions\Checkout\SettlePayment;
use App\Modules\Payments\Contracts\BankState;
use App\Modules\Payments\Contracts\BankTry;
use App\Modules\Payments\Jobs\RefuseOldHeldPaymentsJob;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminNavTree;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * Held money is work that finance sees on every page of the office: the number beside "Money" in the menu, the same one on the first page
 * of money, and the list behind it. It matters most for another sum or currency: the patient reads that it goes back, and no clock does it.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    $this->ann = OfficeFixtures::office(['FIN'], 'Ann Office');
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->held = function (int $day, int $paisa, string $currency = 'BDT', bool $isRisky = false): Payment {
        $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor ??= CalendarFixtures::doctor(), "2027-01-{$day} 09:00"));
        $id = (string) Pay::start($this->user, $booking->id)->paymentId;
        app()->forgetScopedInstances();
        app(SettlePayment::class)->handle($id, [new BankTry(BankState::Valid, "B-{$day}", "V-{$day}", $paisa, $currency, $isRisky)]);

        return Payment::query()->findOrFail($id);
    };
    /** @return array<string, mixed> everything the page was given, with what the whole site shares */
    $this->page = function (string $url, ?User $who = null): array {
        Back::signIn($who ?? $this->ann);

        return json_decode((string) json_encode(OfficeFixtures::visit($url)->assertOk()->viewData('page')), true)['props'];
    };
});

it('stands beside "Money" on every page of the office until somebody has decided it', function (int $paisa, string $currency, bool $isRisky): void {
    expect(($this->page)('/admin'))->not->toHaveKey('menuCounts');
    $payment = ($this->held)(17, $paisa, $currency, $isRisky);
    expect($payment->status)->toBe('on_hold');

    foreach (['/admin', '/admin/money', '/admin/money/papers'] as $url) {
        expect(($this->page)($url)['menuCounts'] ?? null)->toBe(['money' => 1], $url);
    }
    $home = ($this->page)('/admin/money');
    expect($home['heldCount'])->toBe(1)->and(array_column(($this->page)($home['urls']['held'])['payments']['data'], 'id'))->toBe([$payment->id])
        ->and(($this->page)("/admin/money/payments/{$payment->id}")['held']['refuseUrl'])->not->toBeNull();

    app()->forgetScopedInstances();
    if (! app(DecideHeldPayment::class)->refuse($this->ann, $payment->id, 'We asked the bank about it.')) {
        // Dollars go back by hand in the panel of the bank, so a second person agrees. Until then it waits.
        expect(($this->page)('/admin')['menuCounts'])->toBe(['money' => 1]);
        app()->forgetScopedInstances();
        app(DecideApproval::class)->handle(OfficeFixtures::office(['FIN'], 'Ben Office'), MoneyApproval::query()->sole()->id, true);
    }
    expect($payment->refresh()->status)->not->toBe('on_hold')->and(($this->page)('/admin'))->not->toHaveKey('menuCounts');
})->with(['one taka less' => [49900, 'BDT', false], 'dollars' => [50000, 'USD', false], 'risky' => [50000, 'BDT', true]]);

it('stays there when no clock ends it', function (): void {
    ($this->held)(17, 49900);
    ($this->held)(18, 50000, isRisky: true);
    expect(($this->page)('/admin')['menuCounts'])->toBe(['money' => 2]);

    $this->clock->advance('30 days');
    app()->call([new RefuseOldHeldPaymentsJob, 'handle']);
    expect(($this->page)('/admin')['menuCounts'])->toBe(['money' => 1]);
});

it('is told only to whoever sees the page and may decide', function (string $role, bool $sees): void {
    ($this->held)(17, 49900);
    $staff = OfficeFixtures::office([$role], 'Ben Office');
    $props = ($this->page)('/admin', $staff);

    expect(array_key_exists('money', $props['menuCounts'] ?? []))->toBe($sees)
        ->and(! $sees || in_array('money', AdminNavTree::visibleItems($props['auth']['permissions']), true))->toBeTrue();
})->with(['finance' => ['FIN', true], 'operations' => ['OPS', false], 'content' => ['CE', false], 'admin' => ['ADM', true]]);

it('costs one small count, and nothing for whoever may not decide', function (): void {
    $asked = function (User $who): array {
        Back::signIn($who);
        DB::flushQueryLog();
        DB::enableQueryLog();
        OfficeFixtures::visit('/admin')->assertOk();
        DB::disableQueryLog();

        // The work desk of the first page asks for its own line, once (DeskCountTest).
        return array_values(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, '"payments"') && ! str_contains($sql, 'AS oldest')));
    };

    expect($asked($this->ann))->toBe(['select count(*) as "aggregate" from "payments" where "status" = ?'])
        ->and($asked(OfficeFixtures::office(['OPS'], 'Ben Office')))->toBe([]);
});
