<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Audit\AuditContext;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Doctors\Contracts\BookableCheck;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Who may sign, asked inside the transaction behind its locks (plan-WP-17 decision 21). The trigger asks login and doctor once more. */
final class MaySignNow
{
    public function __construct(
        private readonly SigningReady $ready,
        private readonly BookableCheck $doctors,
        private readonly StepUpGate $stepUp,
        private readonly AuditContext $context,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * @return string the device session that signs
     *
     * @throws RxProblem
     */
    public function assert(string $doctorId): string
    {
        $missing = $this->ready->missing();
        if ($missing !== []) {
            throw new RxProblem('signing_locked', facts: ['missing' => $missing]);
        }
        if (! $this->doctors->mayPractise($doctorId)) {
            throw new RxProblem('may_not_practise');
        }
        $device = $this->context->deviceSessionId() ?? throw new RxProblem('sign_in_again', 403);
        $begun = DB::table('device_sessions')->where('id', $device)->value('created_at');
        $oldest = $this->clock->now()->subHours($this->settings->int('rx.sign_session_max_hours'));
        if (! is_string($begun) || (CarbonImmutable::parse($begun)->lessThan($oldest) && ! $this->stepUp->isFresh())) {
            throw new RxProblem('second_step_needed', 403);
        }

        return $device;
    }
}
