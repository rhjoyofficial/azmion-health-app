<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Health\HealthCheck;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Models\CallLookState;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use RuntimeException;

/**
 * Red when our own look at the rooms stands still while a call is open, or when a consult has waited too long for the office
 * (`calls.office_answer_hours`; plan-WP-16 decisions 10, 11 and 39). CallServerCheck asks the call server itself.
 */
final class CallsCheck implements HealthCheck
{
    public function __construct(private readonly SettingsService $settings, private readonly Clock $clock) {}

    public function name(): string
    {
        return 'calls_look';
    }

    public function run(): void
    {
        $now = $this->clock->now();
        $nodes = CallSession::query()->whereNull('ended_at')->where('created_at', '<=', $now->subSeconds(CallClock::HOLE_SECONDS))->distinct()->pluck('node')->all();
        $fresh = CallLookState::query()->whereIn('node', $nodes)->where('last_good_at', '>=', $now->subSeconds(CallClock::HOLE_SECONDS))->count();
        if ($fresh < count($nodes)) {
            throw new RuntimeException('nobody has looked at the open calls for more than a minute');
        }
        $hours = $this->settings->int('calls.office_answer_hours');
        if (Consult::query()->where('status', ConsultStatus::Ended->value)->whereNull('service_outcome')->where('ended_at', '<', $now->subHours($hours))->exists()) {
            throw new RuntimeException("a consult has waited for the answer of the office for more than {$hours} hours");
        }
    }
}
