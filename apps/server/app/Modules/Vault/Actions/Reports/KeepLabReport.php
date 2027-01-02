<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Reports;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Vault\Actions\Timeline\WriteTimelineEntry;
use App\Modules\Vault\Actions\Uploads\LockUpload;
use App\Modules\Vault\Contracts\PartnerOrderRight;
use App\Modules\Vault\Events\LabReportKept;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\ArrivedPages;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\TimelineRef;
use App\Modules\Vault\Support\UploadStatus;
use App\Modules\Vault\Support\VaultItemKind;
use App\Modules\Vault\Support\VaultProblem;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Makes the upload of a lab a paper in the record of the person of its order, and of nobody else: the person comes from the order, never
 * from the request, and the foreign key (service_order_id, person_id) holds it. Sending it twice keeps one paper. Only the own side sees
 * it (VaultAccess), and it raises no alarm: a value in a picture is read by nobody here (plan-WP-22 decision 18).
 */
final class KeepLabReport
{
    public function __construct(
        private readonly PersonRow $people,
        private readonly PartnerOrderRight $orders,
        private readonly LockUpload $uploads,
        private readonly WriteTimelineEntry $timeline,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(User $actor, string $orderId, string $uploadId): void
    {
        $personId = ($this->orders->mayAdd($actor, $orderId) ?? throw new NotFoundHttpException)->personId;
        DB::transaction(function () use ($actor, $orderId, $personId, $uploadId): void {
            $this->people->lock($personId);
            $order = $this->orders->toAdd($actor, $orderId) ?? throw new NotFoundHttpException;
            $upload = $this->uploads->handle($actor, $personId, $uploadId, $orderId);
            $status = UploadStatus::from($upload->status);
            if ($status === UploadStatus::Confirmed) {
                return;
            }
            if (! $status->isOpen() || $upload->expires_at->lessThanOrEqualTo($this->clock->now())) {
                throw new VaultProblem('upload_closed', 409);
            }
            $files = ArrivedPages::of($upload);

            $item = VaultItem::query()->create([
                'person_id' => $personId, 'service_order_id' => $orderId, 'kind' => VaultItemKind::Report->value, 'title' => $order->title,
                'source' => 'partner_lab', 'status' => 'active', 'file_id' => $files[1], 'occurred_on' => DhakaTime::date($this->clock->now()), 'uploaded_by' => $actor->id,
            ]);
            VaultItemPage::query()->where('upload_session_id', $upload->id)->update(['vault_item_id' => $item->id]);
            $upload->forceFill(['status' => UploadStatus::Confirmed->value, 'vault_item_id' => $item->id])->save();
            $this->timeline->handle($personId, 'report', TimelineRef::VaultItem, $item->id, $this->clock->now(), $order->title);
            $this->audit->audit('vault.lab_report.kept', $item, after: ['service_order_id' => $orderId, 'pages' => count($files)]);
            $this->orders->note($orderId, 'report_added', $actor);
            LabReportKept::dispatch($item->id, $orderId, $personId);
        }, 2);
    }
}
