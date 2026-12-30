<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Core\Ledger\EntryKind;
use App\Models\User;
use App\Modules\Payments\Models\WalletPayout;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: 300 taka asked for to a bank account. toCard() needs a payment that gave this much to the wallet.
 *
 * @extends Factory<WalletPayout>
 */
final class WalletPayoutFactory extends Factory
{
    protected $model = WalletPayout::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'amount_taka' => 300,
            'status' => 'requested',
            'account_name' => 'Rahima Begum',
            'account_enc' => 'A bank, Dhanmondi, 1234567894321',
            'account_last4' => '4321',
            'pay_after' => fn () => CarbonImmutable::now()->addHours(48),
        ];
    }

    public function toCard(string $paymentId, string $userId): static
    {
        return $this->state([
            'user_id' => $userId, 'payment_id' => $paymentId, 'status' => 'approved', 'account_name' => null, 'account_enc' => null, 'account_last4' => null, 'pay_after' => null,
            'agreed_entry_id' => fn (): string => PatientDueFactory::sampleEntryId(EntryKind::WalletPayout),
        ]);
    }

    /** Refused: it has ended, and its account still stands there. */
    public function refused(): static
    {
        return $this->afterCreating(function (WalletPayout $payout): void {
            $payout->forceFill(['status' => 'refused', 'ended_at' => CarbonImmutable::now()])->save();
        });
    }
}
