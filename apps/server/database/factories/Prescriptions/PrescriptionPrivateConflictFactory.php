<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionPrivateConflict;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a serious, unread note about two lines.
 *
 * @extends Factory<PrescriptionPrivateConflict>
 */
final class PrescriptionPrivateConflictFactory extends Factory
{
    protected $model = PrescriptionPrivateConflict::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['item_id' => PrescriptionItem::factory(), 'hidden_item_id' => PrescriptionItem::factory(), 'serious' => true];
    }
}
