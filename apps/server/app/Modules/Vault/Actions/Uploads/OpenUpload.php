<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Uploads;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\UploadStatus;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultRight;
use Illuminate\Support\Facades\DB;

/**
 * Begins an upload: how many pages will come (plan-WP-18 decision 9). It lives for a day. The largest page is written into
 * it, so a change of the setting never refuses the second half of a report.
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
}
