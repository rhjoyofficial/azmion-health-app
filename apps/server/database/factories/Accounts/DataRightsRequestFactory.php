<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DataRightsRequest>
 */
final class DataRightsRequestFactory extends Factory
{
    protected $model = DataRightsRequest::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'requested_by' => User::factory(),
            'type' => 'export',
            'status' => 'received',
            'due_at' => CarbonImmutable::now()->addDays(30),
        ];
    }

    /** plan-WP-08 decision 24: born from a withdrawal of tick 1. */
    public function fromConsentWithdrawal(): static
    {
        return $this->state(fn (array $attributes) => ['origin' => 'consent_withdrawal']);
    }

    /** plan-WP-08 decision 29: opened by operations for the person (AD-23). */
    public function fromOperations(): static
    {
        return $this->state(fn (array $attributes) => ['origin' => 'operations']);
    }

    /**
     * plan-WP-08 decisions 33 and 51: a deletion an admin accepted. The person is switched off until the end of the 60th
     * day (Dhaka) from now; a login of theirs is closed with the same moment, as AcceptDeletion leaves it.
     */
    public function switchedOff(): static
    {
        return $this->state(function (array $attributes): array {
            $now = CarbonImmutable::now();

            return [
                'type' => 'deletion',
                'status' => 'switched_off',
                'requested_by' => fn (array $row): string => (string) (Person::query()->whereKey($row['person_id'])->value('user_id') ?? User::factory()->create()->id),
                'accepted_by' => User::factory()->kind('staff'),
                'switched_off_at' => $now,
                'erase_after' => DhakaTime::dayEnd($now)->addDays(60)->subSecond(),
            ];
        })->afterCreating(function (DataRightsRequest $request): void {
            User::query()->where('account_kind', 'patient')->whereIn('status', ['active', 'locked'])
                ->whereIn('id', Person::query()->select('user_id')->whereKey($request->person_id)->whereNotNull('user_id'))->get()
                ->each(fn (User $user) => $user->forceFill(['closed_at' => $request->switched_off_at, 'status' => $user->status === 'active' ? 'closed' : $user->status])->save());
        });
    }
}
