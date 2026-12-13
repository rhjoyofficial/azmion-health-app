<?php

declare(strict_types=1);

namespace Database\Factories\Calls;

use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\ConsultChecklistItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the doctor said name and degree on a new consult.
 *
 * @extends Factory<ConsultChecklistItem>
 */
final class ConsultChecklistItemFactory extends Factory
{
    protected $model = ConsultChecklistItem::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'consult_id' => Consult::factory(),
            'item_key' => 'said_name_degree',
            'done_at' => CarbonImmutable::now(),
            'not_applicable' => false,
        ];
    }
}
