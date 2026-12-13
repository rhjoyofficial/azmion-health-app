<?php

declare(strict_types=1);

namespace Database\Factories\Services;

use App\Modules\Accounts\Models\Person;
use App\Modules\Services\Models\InsuranceClaim;
use App\Modules\Services\Models\Partner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a draft 2,000 taka claim of a fresh patient to a fresh insurer, for no booking or order yet. walkedTo()
 * reaches a later status the legal way (claims are created as `draft`, plan-WP-05 R2), filling the times and the
 * approved amount each step needs.
 *
 * @extends Factory<InsuranceClaim>
 */
final class InsuranceClaimFactory extends Factory
{
    protected $model = InsuranceClaim::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'insurer_partner_id' => Partner::factory()->kind('insurer'),
            'booking_id' => null,
            'service_order_id' => null,
            'claimed_taka' => 2000,
            'approved_taka' => null,
            'status' => 'draft',
            'document_file_ids' => [],
            'submitted_at' => null,
            'decided_at' => null,
            'decision_note' => null,
        ];
    }

    public function walkedTo(string $status): static
    {
        $steps = self::PATHS[$status];

        return $this->state(['status' => 'draft'])
            ->afterCreating(function (InsuranceClaim $claim) use ($steps): void {
                foreach ($steps as $step) {
                    $values = match ($step) {
                        'submitted' => ['status' => $step, 'submitted_at' => CarbonImmutable::now()],
                        'approved' => ['status' => $step, 'approved_taka' => $claim->getAttribute('claimed_taka'), 'decided_at' => CarbonImmutable::now()],
                        'partly_approved' => ['status' => $step, 'approved_taka' => intdiv((int) $claim->getAttribute('claimed_taka'), 2), 'decided_at' => CarbonImmutable::now()],
                        'rejected' => ['status' => $step, 'decided_at' => CarbonImmutable::now()],
                        default => ['status' => $step],
                    };
                    InsuranceClaim::query()->whereKey($claim->getKey())->update($values);
                }
                $claim->refresh();
            });
    }

    /** @var array<string, list<string>> the legal walk from `draft` to each later status */
    private const PATHS = [
        'draft' => [],
        'submitted' => ['submitted'],
        'approved' => ['submitted', 'approved'],
        'partly_approved' => ['submitted', 'partly_approved'],
        'rejected' => ['submitted', 'rejected'],
        'paid' => ['submitted', 'approved', 'paid'],
    ];
}
