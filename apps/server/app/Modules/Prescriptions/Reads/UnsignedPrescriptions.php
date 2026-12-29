<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Reads;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Consults whose call is over and that nobody has ended yet: no signature and no "no prescription needed" (plan-WP-17 decision 25). The
 * console shows a doctor the own ones, the office all that wait too long (WP-19, WP-24). The oldest first.
 */
final readonly class UnsignedPrescriptions
{
    public function __construct(private SettingsService $settings, private Clock $clock) {}

    /** Rows of `consults`. */
    public function for(string $doctorId): Builder
    {
        return $this->open()->where('doctor_id', $doctorId);
    }

    public function forOffice(): Builder
    {
        return $this->since($this->settings->int('rx.unsigned_office_minutes'));
    }

    public function toRemind(): Builder
    {
        return $this->since($this->settings->int('rx.unsigned_remind_minutes'));
    }

    private function since(int $minutes): Builder
    {
        // Written out: a time that goes through the query builder loses its microseconds.
        return $this->open()->where('ended_at', '<=', $this->clock->now()->subMinutes($minutes)->format('Y-m-d H:i:s.uP'));
    }

    private function open(): Builder
    {
        return DB::table('consults')->where('status', 'ended')->orderBy('ended_at')->orderBy('id');
    }
}
