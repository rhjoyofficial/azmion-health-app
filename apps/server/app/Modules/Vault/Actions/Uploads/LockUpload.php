<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Uploads;

use App\Models\User;
use App\Modules\Vault\Models\UploadSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Holds one upload until the transaction ends (plan-WP-18 decision 28: after the person, before the item). An upload is known
 * only to the login that opened it, for the person it was opened for; to anybody else it is not there.
 */
final class LockUpload
{
    public function handle(User $actor, string $personId, string $uploadId): UploadSession
    {
        // A write, not a FOR UPDATE: only then does a second transaction above READ COMMITTED start again with fresh eyes.
        $held = Str::isUuid($uploadId)
            ? DB::update('UPDATE upload_sessions SET updated_at = updated_at WHERE id = ? AND person_id = ? AND user_id = ?', [$uploadId, $personId, $actor->id])
            : 0;

        return $held === 1 ? UploadSession::query()->findOrFail($uploadId) : throw new NotFoundHttpException;
    }
}
