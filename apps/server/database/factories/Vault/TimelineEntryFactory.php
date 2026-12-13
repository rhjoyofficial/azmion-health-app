<?php

declare(strict_types=1);

namespace Database\Factories\Vault;

use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Models\VaultItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the timeline row of a report in the person's vault (ref_type 'vault_item' names a real item).
 *
 * @extends Factory<TimelineEntry>
 */
final class TimelineEntryFactory extends Factory
{
    protected $model = TimelineEntry::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'occurred_at' => now(),
            'kind' => 'report',
            'ref_type' => 'vault_item',
            'ref_id' => fn (array $attributes): string => VaultItem::factory()->create(['person_id' => $attributes['person_id']])->id,
            'title' => 'Blood test report',
        ];
    }
}
