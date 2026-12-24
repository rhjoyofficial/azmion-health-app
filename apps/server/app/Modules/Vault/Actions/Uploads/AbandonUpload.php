<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Uploads;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\UploadStatus;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultProblem;
use App\Modules\Vault\Support\VaultRight;
use Illuminate\Support\Facades\DB;
use Throwable;

/** The person gives an upload up (plan-WP-18 decision 9): it ends at once, and its files go with it. */
final class AbandonUpload
{
    public function __construct(
        private readonly PersonRow $people,
        private readonly VaultAccess $access,
        private readonly LockUpload $uploads,
        private readonly EmptyUpload $empty,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(User $actor, string $personId, string $uploadId): void
    {
        DB::transaction(function () use ($actor, $personId, $uploadId): void {
            $this->people->lock($personId);
            $this->access->authorize($actor, $personId, VaultRight::Upload);
            $upload = $this->uploads->handle($actor, $personId, $uploadId);
            $status = UploadStatus::from($upload->status);
            if ($status === UploadStatus::Confirmed) {
                throw new VaultProblem('upload_closed', 409);
            }
            if ($status->isOpen()) {
                $upload->forceFill(['status' => UploadStatus::Abandoned->value])->save();
                $this->audit->audit('vault.upload.abandoned', $upload);
            }
        }, 2);

        // On its own: when the storage does not answer, the upload has ended all the same and the hourly job deletes the files.
        try {
            $this->empty->handle($personId, $uploadId);
        } catch (Throwable $failed) {
            report($failed);
        }
    }
}
