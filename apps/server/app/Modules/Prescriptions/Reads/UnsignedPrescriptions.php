<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Reads;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Calls\Models\Consult;
use Illuminate\Database\Eloquent\Builder;

/**
 * Consults whose call is over and that nobody has ended yet: no signature and no "no prescription needed" (plan-WP-17 decision 25). The
 * console shows a doctor the own ones, the office all that wait too long (WP-19, WP-24). The oldest first.
 */
final readonly class UnsignedPrescriptions
{
    public function __construct(private SettingsService $settings, private Clock $clock) {}

    /** @return Builder<Consult> */
    public function for(string $doctorId): Builder
    {
        return $this->since(0)->where('doctor_id', $doctorId);
    }

    /** @return Builder<Consult> */
    public function forOffice(): Builder
    {
        return $this->since($this->settings->int('rx.unsigned_office_minutes'));
    }

    /** @return Builder<Consult> */
    public function toRemind(): Builder
    {
        return $this->since($this->settings->int('rx.unsigned_remind_minutes'));
    }

    /** @return Builder<Consult> */
    private function since(int $minutes): Builder
    {
        return Consult::query()->where('status', 'ended')->where('ended_at', '<=', $this->clock->now()->subMinutes($minutes))->orderBy('ended_at')->orderBy('id');
    }
}
