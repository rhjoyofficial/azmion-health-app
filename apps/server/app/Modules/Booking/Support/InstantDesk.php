<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Settings\SettingsService;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Support\DutySeats;

/**
 * Can "a doctor now" be bought at this moment (plan-WP-12 decision 34)? Nobody is sold a wait that ends with the money back, so the
 * answer is worked out for the priority of whoever asks, and without the doctors who may never take this patient.
 */
final class InstantDesk
{
    /** The ways to talk that are sold. */
    public const array MODES = ['video', 'audio'];

    /** The priority of a patient who ticked a danger sign (decision 40). The browser cannot send one. */
    public const int DANGER = 10;

    public function __construct(
        private readonly DutySeats $seats,
        private readonly NotTheirDoctor $notTheirs,
        private readonly WaitEstimate $wait,
        private readonly SettingsService $settings,
    ) {}

    /** @param  string|null  $personId  null: nobody has said for whom, so every doctor counts */
    public function state(int $priority = 0, ?string $askerId = null, ?string $personId = null): InstantState
    {
        if (GpSpeciality::id() === null || $this->seats->runningShifts(ShiftKind::InstantGp) === []) {
            return new InstantState(InstantState::CLOSED, opensAt: $this->seats->nextStart(ShiftKind::InstantGp));
        }
        $doctors = $this->seats->present(ShiftKind::InstantGp);
        if ($personId !== null && $askerId !== null) {
            $doctors = array_diff($doctors, $this->notTheirs->for($personId, [$askerId], $doctors));
        }
        if ($doctors === []) {
            return new InstantState(InstantState::NO_DOCTOR);
        }
        $minutes = $this->wait->minutes($this->wait->aheadOfNew($priority), count($doctors));

        return new InstantState($minutes > $this->settings->int('queue.instant.max_wait_minutes') ? InstantState::BUSY : InstantState::OPEN, $minutes);
    }
}
