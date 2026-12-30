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
use App\Modules\Vault\Support\UploadDoor;
use App\Modules\Vault\Support\UploadStatus;
use App\Modules\Vault\Support\VaultProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Begins an upload: how many pages will come (plan-WP-18 decision 9). It lives for a day. The largest page is written into
 * it, so a change of the setting never refuses the second half of a report.
 *
 * Two ceilings (review of the uploads, finding 2): how many uploads one login has open in this vault, so nobody can block
 * somebody else, and how much the vault of the person holds. Both are asked here only. An upload that is
 * open may be finished, so a vault can end above its size by what was open.
 *
 * An upload that broke off cannot be finished or discarded, because no page names it again. So at the ceiling the one that has
 * been quiet the longest makes room, one for one. It is refused only when something arrived for every one of them just now.
 */
final class OpenUpload
{
    public const int LIVES_HOURS = 24;

    /**
     * How long nothing has arrived for an upload that broke off. A page is about 1 MB: at 50 kbit/s, a very
     * weak line, it takes about 3 minutes, so 15 minutes without one is no slow page. Not a setting: no reason to change it.
     */
    public const int QUIET_MINUTES = 15;

    public function __construct(
        private readonly PersonRow $people,
        private readonly UploadDoor $door,
        private readonly LockUpload $uploads,
        private readonly AbandonUpload $abandon,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  int  $originalBytes  the word of the client, for show: no limit rests on it
     * @param  string|null  $orderId  the order of a lab, or null: the side of the person
     */
    public function handle(User $actor, string $personId, int $pageCount, bool $fromPdf, int $originalBytes, ?string $orderId = null): UploadSession
    {
        [$upload, $endedId] = DB::transaction(function () use ($actor, $personId, $pageCount, $fromPdf, $originalBytes, $orderId): array {
            $this->people->lock($personId);
            $this->door->authorize($actor, $personId, $orderId);
            $endedId = $this->makeRoom($actor, $personId, $orderId);
            // A report that was paid for finds its place, however full the record of the person is.
            if ($orderId === null) {
                $this->refuseFullVault($personId);
            }

            $upload = UploadSession::query()->create([
                'user_id' => $actor->id,
                'person_id' => $personId,
                'service_order_id' => $orderId,
                'status' => UploadStatus::Received->value,
                'page_count' => $pageCount,
                'from_pdf' => $fromPdf,
                'original_size_bytes' => $originalBytes,
                'target_bytes' => $this->settings->int('uploads.target_kb') * 1024,
                'expires_at' => $this->clock->now()->addHours(self::LIVES_HOURS),
            ]);
            $this->audit->audit('vault.upload.opened', $upload, after: ['page_count' => $pageCount, 'from_pdf' => $fromPdf]);

            return [$upload, $endedId];
        }, 2);
        if ($endedId !== null) {
            $this->abandon->removeFiles($personId, $endedId);
        }

        return $upload;
    }

    /**
     * Under the lock of the person, which every page, original and save of this vault takes too: nothing arrives between the look
     * and the end. An upload whose day is over is not open any more, also before the hourly job has ended it.
     *
     * @return string|null the upload that was ended; its files go after the commit
     */
    private function makeRoom(User $actor, string $personId, ?string $orderId): ?string
    {
        $max = $this->settings->int('vault.max_open_uploads');
        $open = UploadSession::query()->where('person_id', $personId)->where('user_id', $actor->id)->where('service_order_id', $orderId)
            ->whereIn('status', [UploadStatus::Received->value, UploadStatus::Reduced->value])
            ->where('expires_at', '>', $this->clock->now())
            ->withMax('pages', 'created_at')->get();
        if ($open->count() < $max) {
            return null;
        }

        // Sorted here: an ORDER BY id leads the planner to the primary key, past the index of the person (CeilingIndexTest).
        $quietest = $open->sort(fn (UploadSession $a, UploadSession $b): int => [self::lastArrival($a), $a->id] <=> [self::lastArrival($b), $b->id])->first();
        if ($quietest === null || self::lastArrival($quietest) > $this->clock->now()->subMinutes(self::QUIET_MINUTES)->getTimestampMs()) {
            throw new VaultProblem('too_many_open_uploads', 409, values: ['max' => $max]);
        }
        // Locked and read again: a picture that is no picture ends its upload without the lock of the person. Then there is room.
        $upload = $this->uploads->handle($actor, $personId, $quietest->id, $orderId);
        if (! UploadStatus::from($upload->status)->isOpen()) {
            return null;
        }
        $this->abandon->end($upload, 'quiet for '.self::QUIET_MINUTES.' minutes, made room for a new upload');

        return $upload->id;
    }

    /** When something last arrived, in ms: a page has its own time, the opening and the original write the row of the upload. */
    private static function lastArrival(UploadSession $upload): int
    {
        $page = $upload->getAttribute('pages_max_created_at');
        $row = $upload->getAttribute('updated_at');

        return max(is_string($page) ? CarbonImmutable::parse($page)->getTimestampMs() : 0, $row instanceof CarbonImmutable ? $row->getTimestampMs() : 0);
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
