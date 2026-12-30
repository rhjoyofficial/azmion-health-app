<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Items;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Vault\Actions\Timeline\WriteTimelineEntry;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\ConsultPaper;
use App\Modules\Vault\Support\StoredPage;
use App\Modules\Vault\Support\TimelineRef;
use App\Modules\Vault\Support\UploadStatus;
use App\Modules\Vault\Support\VaultItemKind;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Makes a stored picture a paper of the record that belongs to a consult (plan-WP-16 decision 19). It runs inside the transaction of the
 * module of the calls, which holds the locks of the person and of the consult and has asked there whether this login is in the call.
 *
 * What the doctor sends has the source `consult`, so only the own side sees it in the record (VaultAccess).
 */
final class KeepConsultPaper
{
    public function __construct(private readonly WriteTimelineEntry $timeline, private readonly AuditLogger $audit, private readonly Clock $clock) {}

    public function handle(User $sender, string $personId, string $consultId, string $uploadId, StoredPage $page, string $title, bool $isFromDoctor): ConsultPaper
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('KeepConsultPaper runs inside the transaction that holds the locks of the person and of the consult.');
        }
        $upload = UploadSession::query()->where('person_id', $personId)->whereKey($uploadId)->lockForUpdate()->firstOrFail();
        $item = VaultItem::query()->create([
            'person_id' => $personId, 'consult_id' => $consultId, 'kind' => VaultItemKind::Other->value, 'title' => $title,
            'source' => $isFromDoctor ? 'consult' : 'upload', 'status' => 'active', 'file_id' => $page->file->id,
            'occurred_on' => DhakaTime::date($this->clock->now()), 'uploaded_by' => $sender->id,
        ]);
        VaultItemPage::query()->create([
            'upload_session_id' => $upload->id, 'vault_item_id' => $item->id, 'page_no' => 1, 'file_id' => $page->file->id,
            'width_px' => $page->widthPx, 'height_px' => $page->heightPx,
        ]);
        $upload->forceFill(['status' => UploadStatus::Confirmed->value, 'reduced_file_id' => $page->file->id, 'vault_item_id' => $item->id])->save();
        $this->timeline->handle($personId, 'report', TimelineRef::VaultItem, $item->id, $this->clock->now(), $item->title);
        $this->audit->audit('vault.item.created', $item, after: ['kind' => $item->kind, 'pages' => 1]);

        return ConsultPaper::of($item);
    }
}
