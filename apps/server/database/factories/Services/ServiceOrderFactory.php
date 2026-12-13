<?php

declare(strict_types=1);

namespace Database\Factories\Services;

use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\ServiceOrder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a requested 300 taka walk-in lab order of a fresh patient at a fresh lab, ordered by the patient's own
 * login. medicine() makes a pharmacy order with the person's consent record (BR-05). walkedTo() reaches a later
 * status the legal way (the database creates orders only as `requested`, plan-WP-05 R2).
 *
 * @extends Factory<ServiceOrder>
 */
final class ServiceOrderFactory extends Factory
{
    protected $model = ServiceOrder::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'number' => 'SO-2026-'.fake()->unique()->numerify('######'),
            'kind' => 'lab_walk_in',
            'person_id' => Person::factory(),
            'ordered_by' => fn (array $attributes) => Person::query()->whereKey($attributes['person_id'])->value('user_id')
                ?? User::factory(),
            'partner_id' => Partner::factory(),
            'prescription_version_id' => null,
            'consent_record_id' => null,
            'status' => 'requested',
            'scheduled_for' => null,
            'address_enc' => null,
            'checkout_id' => null,
            'total_taka' => 300,
        ];
    }

    /** A medicine order at a pharmacy, with the person's own consent record. */
    public function medicine(): static
    {
        return $this->state(fn (array $attributes) => [
            'kind' => 'medicine',
            'partner_id' => Partner::factory()->kind('pharmacy'),
            'consent_record_id' => fn (array $attributes) => ConsentRecord::factory()->create(['person_id' => $attributes['person_id']])->id,
        ]);
    }

    /** An order in a later status, reached the legal way: insert as requested, then walk the status machine. */
    public function walkedTo(string $status): static
    {
        $steps = self::PATHS[$status];

        return $this->state(['status' => 'requested'])
            ->afterCreating(function (ServiceOrder $order) use ($steps): void {
                foreach ($steps as $step) {
                    $values = ['status' => $step];
                    if ($step === 'scheduled') {
                        $values['scheduled_for'] = CarbonImmutable::now()->addDay();
                    }
                    ServiceOrder::query()->whereKey($order->getKey())->update($values);
                }
                $order->refresh();
            });
    }

    /** @var array<string, list<string>> the legal walk from `requested` to each later status */
    private const PATHS = [
        'requested' => [],
        'accepted' => ['accepted'],
        'scheduled' => ['accepted', 'scheduled'],
        'in_progress' => ['accepted', 'in_progress'],
        'completed' => ['accepted', 'in_progress', 'completed'],
        'cancelled' => ['cancelled'],
        'rejected' => ['rejected'],
    ];
}
