<?php

declare(strict_types=1);

namespace Database\Factories\Calls;

use App\Modules\Calls\Models\CallDrop;
use App\Modules\Calls\Models\CallSession;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the patient dropped just now; no outcome yet. support_task_id and refund_id stay NULL (other groups).
 *
 * @extends Factory<CallDrop>
 */
final class CallDropFactory extends Factory
{
    protected $model = CallDrop::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'call_session_id' => CallSession::factory(),
            'party' => 'patient',
            'dropped_at' => CarbonImmutable::now(),
        ];
    }
}
