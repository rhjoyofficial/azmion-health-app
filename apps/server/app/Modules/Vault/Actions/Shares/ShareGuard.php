<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Shares;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Support\PinResetCooloff;
use App\Modules\Vault\Contracts\ShareableDoctor;
use App\Modules\Vault\Contracts\ShareableDoctors;
use App\Modules\Vault\Support\ApprovedDoctor;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultProblem;
use App\Modules\Vault\Support\VaultRight;

/** What every share Action asks before it writes (plan-WP-18 decisions 28, 39 and 40). */
final class ShareGuard
{
    public function __construct(
        private readonly VaultAccess $access,
        private readonly PersonRow $row,
        private readonly PinResetCooloff $cooloff,
        private readonly ShareableDoctors $doctors,
        private readonly Clock $clock,
    ) {}

    /** The person or a family manager, or 404. */
    public function authorize(User $actor, string $personId): void
    {
        $this->access->authorize($actor, $personId, VaultRight::Share);
    }

    /** Holds the person row and asks again: the actor may have lost the right while waiting. Inside a transaction. */
    public function hold(User $actor, string $personId): void
    {
        $this->row->lock($personId);
        $this->authorize($actor, $personId);
    }

    /** Whoever took over a phone number and reset the PIN cannot send papers out at once (CR-29: no PIN is asked). */
    public function notInCooloff(User $actor): void
    {
        $endsAt = $this->cooloff->active($actor) ? $this->cooloff->endsAt($actor) : null;
        if ($endsAt !== null) {
            $seconds = $endsAt->getTimestamp() - $this->clock->now()->getTimestamp();

            throw new VaultProblem('cooloff_active', 409, values: ['m' => max(1, intdiv($seconds + 59, 60))]);
        }
    }

    /**
     * @param  string|null  $reason  a finer word for a page where no doctor is searched
     *
     * @throws VaultProblem doctor_not_found or doctor_is_you
     */
    public function doctor(User $actor, string $doctorId, string $field = 'form', ?string $reason = null): ShareableDoctor
    {
        $doctor = $this->doctors->find($doctorId) ?? throw new VaultProblem('doctor_not_found', field: $field, reason: $reason);

        return $doctor->id === ApprovedDoctor::idOf($actor) ? throw new VaultProblem('doctor_is_you', field: $field) : $doctor;
    }
}
