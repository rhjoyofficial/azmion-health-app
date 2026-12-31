<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Uploads;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\UploadDoor;
use App\Modules\Vault\Support\UploadStatus;
use App\Modules\Vault\Support\VaultProblem;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The person gives an upload up (plan-WP-18 decision 9): it ends at once, and its files go with it. OpenUpload ends a quiet one
 * the same way, with end() in its transaction and removeFiles() after it.
 */
final class AbandonUpload
{
    public function __construct(
        private readonly PersonRow $people,
        private readonly UploadDoor $door,
        private readonly LockUpload $uploads,
        private readonly EmptyUpload $empty,
        private readonly AuditLogger $audit,
    ) {}

    /** @param string|null $orderId the order of a lab, or null: the side of the person */
    public function handle(User $actor, string $personId, string $uploadId, ?string $orderId = null): void
    {
        DB::transaction(function () use ($actor, $personId, $uploadId, $orderId): void {
            $this->people->lock($personId);
            $this->door->authorize($actor, $personId, $orderId);
            $upload = $this->uploads->handle($actor, $personId, $uploadId, $orderId);
            $status = UploadStatus::from($upload->status);
            if ($status === UploadStatus::Confirmed) {
                throw new VaultProblem('upload_closed', 409);
            }
            if ($status->isOpen()) {
                $this->end($upload);
            }
        }, 2);

        $this->removeFiles($personId, $uploadId);
    }

    /** For a caller that holds the person and the upload, and has seen that it is open. removeFiles() comes after the commit. */
    public function end(UploadSession $upload, ?string $why = null): void
    {
        $upload->forceFill(['status' => UploadStatus::Abandoned->value])->save();
        $this->audit->audit('vault.upload.abandoned', $upload, reason: $why);
    }

    /** On its own: when the storage does not answer, the upload has ended all the same and the hourly job deletes the files. */
    public function removeFiles(string $personId, string $uploadId): void
    {
        try {
            $this->empty->handle($personId, $uploadId);
        } catch (Throwable $failed) {
            report($failed);
        }
    }
}
