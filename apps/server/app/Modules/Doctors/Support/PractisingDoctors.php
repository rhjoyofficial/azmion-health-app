<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Contracts\BookableCheck;
use App\Modules\Doctors\Enums\DoctorStatus;
use Illuminate\Support\Facades\DB;

/** BookableCheck over the doctor's row. A registration ends with its last day in Dhaka, not at midnight UTC. */
final class PractisingDoctors implements BookableCheck
{
    public function __construct(private readonly Clock $clock) {}

    public function mayPractise(string $doctorId): bool
    {
        return DB::table('doctors')->where('id', $doctorId)
            ->where('status', DoctorStatus::Approved->value)
            ->whereNull('erased_at')
            ->where('credentials_valid_until', '>=', DhakaTime::date($this->clock->now()))
            ->exists();
    }
}
