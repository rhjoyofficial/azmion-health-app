<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Core\Ledger\EntryKind;
use App\Models\User;
use App\Modules\Payments\Models\WalletAdjustment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: 200 taka of goodwill.
 *
 * @extends Factory<WalletAdjustment>
 */
final class WalletAdjustmentFactory extends Factory
{
    protected $model = WalletAdjustment::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'direction' => 'up',
            'amount_taka' => 200,
            'reason' => 'The call broke off twice',
            'made_by' => fn () => User::factory()->kind('staff'),
            'entry_id' => fn (): string => PatientDueFactory::sampleEntryId(EntryKind::WalletAdjusted),
        ];
    }
}
