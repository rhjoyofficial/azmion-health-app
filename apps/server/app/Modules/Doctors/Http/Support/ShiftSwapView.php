<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support;

use App\Models\User;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use Illuminate\Support\Collection;

/**
 * The swap part of DC-18 and AD-14 (plan-WP-11 decision 45). Owner: group E2, who fills each method; the pages of E1 call
 * them already. Until then nothing can be asked and nothing is shown.
 */
final class ShiftSwapView
{
    /**
     * `swapRequest` and `requestSwapUrl` of the reader's own seats.
     *
     * @param  Collection<int, DutyShiftMember>  $ownSeats
     * @return array<string, array{swapRequest: array<string, mixed>|null, requestSwapUrl: string|null}> by member id
     */
    public function own(User $reader, Collection $ownSeats): array
    {
        return [];
    }

    /**
     * `swapAsks`: requests that wait for the reader's yes or no.
     *
     * @return list<array<string, mixed>>
     */
    public function asks(User $reader): array
    {
        return [];
    }

    /**
     * `swapDecisions` of a supervisor.
     *
     * @param  Collection<int, DutyShift>  $supervised
     * @return list<array<string, mixed>>
     */
    public function decisions(User $reader, Collection $supervised): array
    {
        return [];
    }

    /**
     * `swapRequests` of AD-14: asked for while its tab is open only (review L7).
     *
     * @return list<array<string, mixed>>
     */
    public function open(User $reader): array
    {
        return [];
    }
}
