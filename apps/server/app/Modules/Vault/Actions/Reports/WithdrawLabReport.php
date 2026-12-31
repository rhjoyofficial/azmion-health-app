<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Reports;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\ForgetHiddenItem;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Vault\Actions\Timeline\RemoveTimelineEntry;
use App\Modules\Vault\Contracts\PartnerOrderRight;
use App\Modules\Vault\Events\LabReportWithdrawn;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\TimelineRef;
use App\Modules\Vault\Support\VaultNotices;
use App\Modules\Vault\Support\VaultProblem;
use App\Modules\Vault\Support\WithdrawnReports;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Takes a wrong report out of the record (plan-WP-22 decision 17): by the lab for some hours, later by the office, which names the order
 * and does not see the paper. The pictures open for nobody from this moment, and no share is left; the files stay for whoever looks into
 * it. When a doctor has read it, a line stays for the patient and that doctor, without the pictures: WithdrawnReports.
 */
final class WithdrawLabReport
{
    /** vault_items_withdrawn_check */
    public const array REASONS = ['wrong_person', 'wrong_file', 'unreadable'];

    public function __construct(
        private readonly PersonRow $people,
        private readonly PartnerOrderRight $orders,
        private readonly DoctorShares $shares,
        private readonly RemoveTimelineEntry $timeline,
        private readonly ForgetHiddenItem $hidden,
        private readonly VaultNotices $notices,
        private readonly WithdrawnReports $withdrawn,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @param value-of<self::REASONS> $reason */
    public function handle(User $actor, string $orderId, string $itemId, string $reason): void
    {
        DB::transaction(function () use ($actor, $orderId, $itemId, $reason): void {
            $this->people->lock(self::find($orderId, $itemId)->person_id);
            $item = self::find($orderId, $itemId);
            $may = $this->orders->toWithdraw($actor, $orderId, $item->created_at) ?? throw new NotFoundHttpException;
            if ($item->withdrawn_at !== null) {
                return;
            }
            if (! $may) {
                throw new VaultProblem('report_withdraw_late', 409);
            }
            $now = $this->clock->now();
            // Deleted and not hidden: every reader, the copy of the data too, leaves a deleted paper out.
            $item->forceFill(['status' => 'deleted', 'deleted_at' => $now, 'withdrawn_at' => $now, 'withdrawn_reason' => $reason])->save();
            $this->shares->endOfItem($item->person_id, $item->id, 'lab report withdrawn');
            $this->timeline->handle(TimelineRef::VaultItem, $item->id);
            $this->hidden->handle($item->person_id, HiddenItemType::VaultItem, $item->id);
            $this->audit->audit('vault.lab_report.withdrawn', $item, after: ['service_order_id' => $orderId], reason: $reason);
            $this->orders->note($orderId, 'report_withdrawn', $actor);
            $doctors = $this->withdrawn->doctorsWhoRead($item->person_id, $item->id);
            $this->notices->reportWithdrawn($item->id, $item->person_id, $doctors);
            LabReportWithdrawn::dispatch($item->id, $orderId, $item->person_id, $reason, $doctors);
        }, 2);
    }

    private static function find(string $orderId, string $itemId): VaultItem
    {
        return (Str::isUuid($orderId) && Str::isUuid($itemId)
            ? VaultItem::query()->whereKey($itemId)->where('service_order_id', $orderId)->where('source', 'partner_lab')->first()
            : null) ?? throw new NotFoundHttpException;
    }
}
