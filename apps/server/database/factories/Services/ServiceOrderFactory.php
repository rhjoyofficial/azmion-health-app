<?php

declare(strict_types=1);

namespace Database\Factories\Services;

use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a requested 300 taka walk-in lab order of a fresh patient at a fresh lab, ordered by the patient's own
 * login, without lines and without a fixed price. medicine() makes a pharmacy order with the person's consent record
 * (BR-05). priced(), sent() and walkedTo() go the legal way (plan-WP-22, 022000): the lines, then the price, then the
 * basket (left open: no money is booked here), then the partner sees it, then the status moves.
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

    /** One line, and the price is fixed. */
    public function priced(int $taka = 300): static
    {
        return $this->state(['total_taka' => $taka])->afterCreating(static function (ServiceOrder $order): void {
            self::price($order);
        });
    }

    /** Paid with our share of 10 %, and the partner sees it. */
    public function sent(): static
    {
        return $this->afterCreating(static function (ServiceOrder $order): void {
            self::send($order);
        });
    }

    /** An order in a later status, reached the legal way: insert as requested, then walk the status machine. */
    public function walkedTo(string $status): static
    {
        $steps = self::PATHS[$status];

        return $this->state(['status' => 'requested'])
            ->afterCreating(function (ServiceOrder $order) use ($steps): void {
                if ($steps !== [] && $steps !== ['cancelled']) {
                    self::send($order);
                }
                foreach ($steps as $step) {
                    $values = ['status' => $step];
                    if ($step === 'scheduled') {
                        $values['scheduled_for'] = CarbonImmutable::now()->addDay();
                    }
                    if (in_array($step, ['cancelled', 'rejected'], true) && $order->getAttribute('checkout_id') !== null) {
                        $values += ['refund_bp' => 10000, 'refund_reason' => $step === 'rejected' ? 'partner_declined' : 'order_cancelled',
                            'refund_decided_at' => CarbonImmutable::now()];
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

    private static function price(ServiceOrder $order): void
    {
        $order->refresh();
        if ($order->getAttribute('priced_at') !== null) {
            return;
        }
        if (ServiceOrderItem::query()->where('order_id', $order->getKey())->doesntExist()) {
            ServiceOrderItem::factory()->create(['order_id' => $order->getKey(), 'unit_price_taka' => $order->getAttribute('total_taka')]);
        }
        $order->update(['priced_at' => CarbonImmutable::now()]);
    }

    private static function send(ServiceOrder $order): void
    {
        self::price($order);
        if ($order->getAttribute('sent_at') !== null) {
            return;
        }
        $total = (int) $order->getAttribute('total_taka');
        if ($total > 0) {
            $basket = Checkout::factory()->create(['person_id' => $order->getAttribute('person_id'), 'purpose_type' => 'service_order',
                'purpose_id' => $order->getKey(), 'subtotal_taka' => $total, 'total_taka' => $total]);
            $order->update(['checkout_id' => $basket->id, 'commission_bp' => 1000, 'partner_share_taka' => $total - intdiv($total, 10)]);
        }
        $order->update(['sent_at' => CarbonImmutable::now()]);
    }
}
