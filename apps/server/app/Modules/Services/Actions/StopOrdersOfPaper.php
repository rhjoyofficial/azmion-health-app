<?php

declare(strict_types=1);

namespace App\Modules\Services\Actions;

use App\Core\Time\Clock;
use App\Modules\Prescriptions\Support\PharmacyPapers;
use App\Modules\Services\Actions\Office\SetPartnerStatus;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\EndOrder;
use App\Modules\Services\Support\OrderAccess;
use App\Modules\Services\Support\OrderMoves;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A prescription that was replaced or cancelled stops its orders (plan-WP-22 decision 6): what has not left the pharmacy ends with all of the
 * money back. A parcel that is on its way cannot be stopped here, so our office phones (AD-49).
 */
final class StopOrdersOfPaper
{
    private const int AT_ONCE = 500;

    public function __construct(
        private readonly PharmacyPapers $papers,
        private readonly OrderMoves $moves,
        private readonly EndOrder $end,
        private readonly Clock $clock,
    ) {}

    /** Heard from the paper itself. */
    public function ofVersion(string $versionId): void
    {
        foreach (ServiceOrder::query()->where('prescription_version_id', $versionId)->whereIn('status', SetPartnerStatus::OPEN)->orderBy('id')->pluck('id') as $id) {
            $this->stop((string) $id);
        }
    }

    /** Every living order whose paper has ended: finds what an event has missed. */
    public function all(): void
    {
        ServiceOrder::query()->where('kind', OrderAccess::MEDICINE)->whereIn('status', SetPartnerStatus::OPEN)->whereNull('call_due_at')
            ->chunkById(self::AT_ONCE, function (Collection $orders): void {
                $ended = $this->papers->ended(array_values($orders->pluck('prescription_version_id')->filter()->map(strval(...))->unique()->all()));
                foreach ($orders->whereIn('prescription_version_id', $ended) as $order) {
                    try {
                        $this->stop($order->id);
                    } catch (Throwable $e) {
                        // One that fails does not keep the others.
                        report($e);
                    }
                }
            });
    }

    private function stop(string $orderId): void
    {
        DB::transaction(function () use ($orderId): void {
            $order = $this->moves->hold($orderId);
            if ($order === null || ! in_array($order->status, SetPartnerStatus::OPEN, true) || $order->prescription_version_id === null || $this->papers->isValid($order->prescription_version_id)) {
                return;
            }
            if ($order->step !== 'on_the_way') {
                $this->end->handle($order, 'cancelled', 'prescription_stopped', 'prescription_stopped');
            } elseif (! $order->events()->where('note', 'paper_changed_on_the_way')->exists()) {
                $this->moves->change($order, 'call_due', ['call_due_at' => $this->clock->now()], 'paper_changed_on_the_way');
            }
        }, 3);
    }
}
