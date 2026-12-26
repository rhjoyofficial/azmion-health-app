<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Uploads;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItemPage;
use App\Modules\Vault\Support\FilesPointedAt;
use App\Modules\Vault\Support\MayDestroy;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\UploadStatus;
use Illuminate\Support\Facades\DB;

/**
 * Deletes the pages and the original PDF of an upload that ended without a paper (plan-WP-18 decision 9). Under a legal hold
 * and for a switched-off account nothing goes: the hourly job comes back.
 */
final class EmptyUpload
{
    public function __construct(
        private readonly PersonRow $people,
        private readonly MayDestroy $mayDestroy,
        private readonly FilesPointedAt $references,
        private readonly FileStore $files,
    ) {}

    /** @return int how many files were deleted */
    public function handle(string $personId, string $uploadId): int
    {
        return DB::transaction(function () use ($personId, $uploadId): int {
            $this->people->lock($personId);
            $held = DB::update('UPDATE upload_sessions SET updated_at = updated_at WHERE id = ? AND person_id = ?', [$uploadId, $personId]);
            if ($held === 0 || ! $this->mayDestroy->for($personId)) {
                return 0;
            }
            $upload = UploadSession::query()->findOrFail($uploadId);
            if (UploadStatus::from($upload->status)->isOpen() || $upload->vault_item_id !== null) {
                return 0;
            }

            $loose = $upload->pages()->whereNull('vault_item_id')->pluck('file_id', 'id');
            $fileIds = array_values(array_unique(array_filter([...$loose->values()->all(), $upload->original_file_id, $upload->reduced_file_id], is_string(...))));
            VaultItemPage::query()->whereKey($loose->keys()->all())->delete();
            $upload->forceFill(['original_file_id' => null, 'reduced_file_id' => null])->save();

            $kept = $this->references->among($fileIds);
            $files = StoredFile::query()->whereIn('id', array_diff($fileIds, $kept))->whereNull('deleted_at')->orderBy('id')->get();
            // Last: the bytes do not come back with a rollback.
            foreach ($files as $file) {
                $this->files->delete($file, 'upload not saved');
            }

            return $files->count();
        }, 2);
    }
}
