<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Items;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Vault\Actions\Timeline\WriteTimelineEntry;
use App\Modules\Vault\Actions\Uploads\LockUpload;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\TimelineRef;
use App\Modules\Vault\Support\UploadStatus;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultItemKind;
use App\Modules\Vault\Support\VaultProblem;
use App\Modules\Vault\Support\VaultRight;
use Illuminate\Support\Facades\DB;

/**
 * Turns an upload into one paper (plan-WP-18 decision 16). Sending it twice gives the same paper, and the second time the
 * right to that paper is asked again: it may have been hidden from this person or deleted since.
 */
final class CreateVaultItem
{
    public function __construct(
        private readonly PersonRow $people,
        private readonly VaultAccess $access,
        private readonly LockUpload $uploads,
        private readonly WriteTimelineEntry $timeline,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @param  string  $occurredOn  the day on the paper, `YYYY-MM-DD` */
    public function handle(User $actor, string $personId, string $uploadId, VaultItemKind $kind, string $title, string $occurredOn): VaultItem
    {
        return DB::transaction(function () use ($actor, $personId, $uploadId, $kind, $title, $occurredOn): VaultItem {
            $this->people->lock($personId);
            $this->access->authorize($actor, $personId, VaultRight::Upload);
            $upload = $this->uploads->handle($actor, $personId, $uploadId);

            $status = UploadStatus::from($upload->status);
            if ($status === UploadStatus::Confirmed) {
                $item = VaultItem::query()->findOrFail($upload->vault_item_id);
                $this->access->authorizeItem($actor, $item, VaultRight::Read);

                return $item;
            }
            if (! $status->isOpen() || $upload->expires_at->lessThanOrEqualTo($this->clock->now())) {
                throw new VaultProblem('upload_closed', 409);
            }
            $files = $this->pagesOf($upload);

            $item = VaultItem::query()->create([
                'person_id' => $personId, 'kind' => $kind->value, 'title' => $title, 'source' => 'upload', 'status' => 'active',
                'file_id' => $files[1], 'original_file_id' => $upload->original_file_id, 'occurred_on' => $occurredOn, 'uploaded_by' => $actor->id,
            ]);
            VaultItemPage::query()->where('upload_session_id', $upload->id)->update(['vault_item_id' => $item->id]);
            $upload->forceFill(['status' => UploadStatus::Confirmed->value, 'vault_item_id' => $item->id])->save();
            $this->timeline->handle($personId, 'report', TimelineRef::VaultItem, $item->id, DhakaTime::dayStart($occurredOn), $title);
            $this->audit->audit('vault.item.created', $item, after: ['kind' => $kind->value, 'pages' => count($files)]);

            return $item;
        }, 2);
    }

    /**
     * The file of each page, when every announced page has arrived.
     *
     * @return array<int, string> page number => file id
     */
    private function pagesOf(UploadSession $upload): array
    {
        $files = [];
        foreach ($upload->pages()->get() as $page) {
            $files[$page->page_no] = $page->file_id;
        }
        $missing = array_diff(range(1, $upload->page_count), array_keys($files));
        if ($missing !== []) {
            throw new VaultProblem('upload_incomplete', 409, values: ['pages' => implode(', ', $missing)]);
        }

        return $files;
    }
}
