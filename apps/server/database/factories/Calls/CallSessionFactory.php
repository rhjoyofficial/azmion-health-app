<?php

declare(strict_types=1);

namespace Database\Factories\Calls;

use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: the first attempt of a consult in progress, started now.
 *
 * @extends Factory<CallSession>
 */
final class CallSessionFactory extends Factory
{
    protected $model = CallSession::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'consult_id' => Consult::factory()->inProgress(),
            'attempt_no' => 1,
            'livekit_room' => 'consult-'.Str::uuid7(),
            'started_at' => CarbonImmutable::now(),
        ];
    }
}
