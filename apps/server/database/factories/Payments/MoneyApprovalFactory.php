<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Core\Database\Casts\Bytea;
use App\Models\User;
use App\Modules\Payments\Models\MoneyApproval;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: a pending request to waive a due of 2000 taka.
 *
 * @extends Factory<MoneyApproval>
 */
final class MoneyApprovalFactory extends Factory
{
    protected $model = MoneyApproval::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'kind' => 'due_waiver',
            'subject_id' => fn (): string => (string) Str::uuid7(),
            'amount_taka' => 2000,
            'reason' => 'The doctor asked us to waive it.',
            'payload_hash' => fn () => Bytea::literal(random_bytes(32)),
            'requested_by' => User::factory(),
            'status' => 'pending',
            'expires_at' => fn () => CarbonImmutable::now()->addDays(7),
        ];
    }
}
