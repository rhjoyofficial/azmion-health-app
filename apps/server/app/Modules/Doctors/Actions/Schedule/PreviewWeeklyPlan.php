<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Schedule;

use App\Modules\Doctors\Support\CalendarChange;
use App\Modules\Doctors\Support\CalendarLock;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\WeeklyPlan;
use Illuminate\Support\Facades\DB;

/**
 * What a weekly plan would change, without saving it: the save itself, in a transaction that is always rolled back. A count
 * worked out in another way would one day differ from what the save does. No version is asked, nothing is told to anyone.
 *
 * @phpstan-import-type Block from WeeklyPlan
 * @phpstan-import-type KeptSlot from ReconcileSlots
 */
final readonly class PreviewWeeklyPlan
{
    public function __construct(private WeeklyPlan $plan, private CalendarChange $change, private ReconcileSlots $reconcile) {}

    /**
     * @param  list<Block>  $blocks
     * @return array{removed: int, added: int, kept: list<KeptSlot>}
     *
     * @throws DoctorProblem
     */
    public function handle(string $doctorId, string $effectiveFrom, array $blocks): array
    {
        DB::beginTransaction();
        try {
            CalendarLock::take($doctorId);
            $this->change->doctor($doctorId);
            $this->plan->replaceFrom($doctorId, $effectiveFrom, $blocks);
            $changes = $this->reconcile->handle($doctorId);

            return ['removed' => $changes['withdrawn'], 'added' => $changes['made'] + $changes['reopened'], 'kept' => $changes['kept']];
        } finally {
            DB::rollBack();
        }
    }
}
