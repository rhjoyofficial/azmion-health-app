<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Uploads;

use App\Core\Audit\AuditLogger;
use App\Core\Files\Bucket;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\UploadStatus;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultProblem;
use App\Modules\Vault\Support\VaultRight;
use Illuminate\Support\Facades\DB;

/**
 * Begins an upload: how many pages will come (plan-WP-18 decision 9). It lives for a day. The largest page is written into
 * it, so a change of the setting never refuses the second half of a report.
 *
 * Two ceilings (review of the uploads, finding 2): how many uploads one login has open in this vault, so nobody can block
 * somebody else, and how much the vault of the person holds. Both are asked here only. An upload that is
 * open may be finished, so a vault can end above its size by what was open.
 */
final class OpenUpload
{
    public const int LIVES_HOURS = 24;

    public function __construct(
        private readonly PersonRow $people,
        private readonly VaultAccess $access,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @param  int  $originalBytes  the word of the client, for show: no limit rests on it */
    public function handle(User $actor, string $personId, int $pageCount, bool $fromPdf, int $originalBytes): UploadSession
    {
        return DB::transaction(function () use ($actor, $personId, $pageCount, $fromPdf, $originalBytes): UploadSession {
            $this->people->lock($personId);
            $this->access->authorize($actor, $personId, VaultRight::Upload);
            $this->refuseTooManyOpen($actor->id, $personId);
            $this->refuseFullVault($personId);

            $upload = UploadSession::query()->create([
                'user_id' => $actor->id,
                'person_id' => $personId,
                'status' => UploadStatus::Received->value,
                'page_count' => $pageCount,
                'from_pdf' => $fromPdf,
                'original_size_bytes' => $originalBytes,
                'target_bytes' => $this->settings->int('uploads.target_kb') * 1024,
                'expires_at' => $this->clock->now()->addHours(self::LIVES_HOURS),
            ]);
            $this->audit->audit('vault.upload.opened', $upload, after: ['page_count' => $pageCount, 'from_pdf' => $fromPdf]);

            return $upload;
        }, 2);
    }

    /** One whose day is over is not open any more, also before the hourly job has ended it. */
    private function refuseTooManyOpen(string $userId, string $personId): void
    {
        $max = $this->settings->int('vault.max_open_uploads');
        $open = UploadSession::query()->where('person_id', $personId)->where('user_id', $userId)
            ->whereIn('status', [UploadStatus::Received->value, UploadStatus::Reduced->value])
            ->where('expires_at', '>', $this->clock->now())
            ->count();
        if ($open >= $max) {
            throw new VaultProblem('too_many_open_uploads', 409, values: ['max' => $max]);
        }
    }

    /** Living files: the pages of a deleted paper count until the hourly job has deleted them. */
    private function refuseFullVault(string $personId): void
    {
        $maxMb = $this->settings->int('vault.max_stored_mb');
        $bytes = (int) StoredFile::query()->where('bucket', Bucket::Vault->value)->where('owner_person_id', $personId)
            ->whereNull('deleted_at')->sum('size_bytes');
        if ($bytes >= $maxMb * 1024 * 1024) {
            throw new VaultProblem('vault_full', 409, values: ['mb' => $maxMb]);
        }
    }
}
