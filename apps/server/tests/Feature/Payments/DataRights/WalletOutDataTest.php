<?php

declare(strict_types=1);

use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataRegistry;
use App\Models\User;
use App\Modules\Payments\DataRights\MoneySection;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\WalletAdjustment;
use App\Modules\Payments\Models\WalletPayout;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\PayFixtures as Pay;

/* Wallet money that left, and wallets corrected by hand, in the copy of somebody's data and at a deletion (plan-WP-13 decision 48, 13b). */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    Pay::books();
    DeletionFixtures::everythingIsBuilt();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->blockers = fn (): array => app(PersonDataRegistry::class)->blockersFor($this->person->id);
    $this->lines = function (): array {
        $bundle = new ExportBundle;
        app(PersonDataRegistry::class)->section(MoneySection::KEY)?->export($this->person->id, $bundle);

        return array_values(array_filter($bundle->sections()[MoneySection::KEY]['lines'], static fn (array $line): bool => $line['label'] === 'money_wallet_out'));
    };
});

it('stays while wallet money of theirs is on its way out, and not after', function (): void {
    $payout = WalletPayout::factory()->create(['user_id' => $this->user->id]);
    WalletPayout::factory()->create();
    expect(($this->blockers)())->toBe(['money_under_way']);

    $payout->update(['status' => 'refused', 'ended_at' => $this->clock->now()]);
    expect(($this->blockers)())->toBe([]);
});

it('stands in the copy with day, sum, end and the account they gave', function (): void {
    WalletPayout::factory()->refused()->create(['user_id' => $this->user->id, 'created_at' => $this->clock->now()]);
    WalletPayout::factory()->create();
    Pay::wallet($this->user->id, 10);

    $lines = ($this->lines)();
    expect($lines)->toHaveCount(1)
        ->and($lines[0]['parts'])->toBe(['2027-01-15', '৳300', ['word' => 'money_wallet_out.refused'], ['word' => 'money_wallet_out_to.account'], 'Rahima Begum', 'A bank, Dhanmondi, 1234567894321']);
});

it('loses the account and our words with the login, and keeps the money and the last digits', function (): void {
    $payout = WalletPayout::factory()->refused()->create(['user_id' => $this->user->id]);
    $other = WalletPayout::factory()->refused()->create();
    $byHand = WalletAdjustment::factory()->create(['user_id' => $this->user->id]);
    $basket = Checkout::factory()->paid()->create(['person_id' => $this->person->id, 'payer_user_id' => $this->user->id]);
    $card = Payment::factory()->paid()->create(['checkout_id' => $basket->id]);
    Refund::factory()->walkedTo('succeeded')->create(['checkout_id' => $basket->id, 'payment_id' => $card->id, 'cash_taka' => 0, 'wallet_taka' => 100, 'destination' => 'wallet', 'completed_at' => $this->clock->now()]);
    $toCard = WalletPayout::factory()->toCard($card->id, $this->user->id)->create(['amount_taka' => 100]);
    $toCard->update(['status' => 'initiated', 'gateway_refund_no' => 'R1', 'sent_at' => $this->clock->now()]);
    $toCard->update(['status' => 'failed', 'ended_at' => $this->clock->now(), 'end_entry_id' => $byHand->entry_id]);
    $difference = MoneyDifference::factory()->create(['kind' => 'refund_unknown', 'payment_id' => null, 'wallet_payout_id' => $toCard->id, 'status' => 'solved', 'solved_by' => User::factory()->kind('staff')->create()->id,
        'solved_at' => $this->clock->now(), 'note' => 'Rahima rang and was upset']);

    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

    expect($request->status)->toBe('done')
        ->and($payout->refresh()->only(['account_name', 'account_enc', 'account_last4', 'amount_taka']))->toBe(['account_name' => null, 'account_enc' => null, 'account_last4' => '4321', 'amount_taka' => 300])
        ->and($byHand->refresh()->reason)->toBe('(erased text)')
        ->and($difference->refresh()->note)->toBe('(erased text)')
        ->and($other->refresh()->account_enc)->toBe('A bank, Dhanmondi, 1234567894321')
        ->and(ErasureFixtures::outcome($request)['wallet_payouts'][0])->toBe('1 anonymised (account_name,account_enc)')
        ->and(ErasureFixtures::outcome($request)['wallet_payouts'][1])->toStartWith('2 kept');
});
