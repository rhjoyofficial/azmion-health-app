<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Models\User;
use App\Modules\Support\Models\SupportThread;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an open support chat started by a fresh patient login, about no particular profile, not yet assigned.
 *
 * @extends Factory<SupportThread>
 */
final class SupportThreadFactory extends Factory
{
    protected $model = SupportThread::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'person_id' => null,
            'kind' => 'chat',
            'subject' => 'Cannot see my prescription',
            'preferred_call_at' => null,
            'status' => 'open',
            'assigned_to' => null,
            'closed_at' => null,
        ];
    }
}
