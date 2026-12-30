<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Room;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\ConsultChecklistItem;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\MayEnter;
use Illuminate\Support\Facades\DB;

/**
 * One point of the checklist, during the call or after it (plan-WP-16 decision 18). It never holds up an end (RT-24): WP-17 asks for the
 * points when the consult is closed, and writes `checklist_done_at` then.
 */
final class TickPoint
{
    public function __construct(private readonly MayEnter $mayEnter, private readonly ConsultRows $rows, private readonly Clock $clock) {}

    /** @param  'open'|'done'|'not_applicable'  $state */
    public function handle(User $doctor, string $consultId, string $key, string $state): void
    {
        EndCall::assertDoctor($this->mayEnter->assert($doctor, Consult::query()->findOrFail($consultId)));
        DB::transaction(function () use ($doctor, $consultId, $key, $state): void {
            $consult = $this->rows->lock($consultId);
            // Asked again on the locked row: the patient may have gone to another doctor while we waited.
            EndCall::assertDoctor($this->mayEnter->assert($doctor, $consult));
            if ($consult->closed_at !== null || in_array($consult->status, [ConsultStatus::PendingPayment->value, ConsultStatus::Cancelled->value], true)) {
                throw CallProblem::over();
            }
            ConsultChecklistItem::query()->updateOrCreate(['consult_id' => $consultId, 'item_key' => $key],
                ['done_at' => $state === 'done' ? $this->clock->now() : null, 'not_applicable' => $state === 'not_applicable']);
        }, 3);
    }
}
