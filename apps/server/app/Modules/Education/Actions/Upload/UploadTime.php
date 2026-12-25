<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Upload;

use App\Core\Time\Clock;
use App\Modules\Education\Models\HealthVideoUpload;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The end of an upload (plan-WP-23 decisions 1 and 4). While the store has no room the film waits: that time does not count, and it is
 * added to the end when a piece is taken again. Each change is one statement, so two requests cannot add it twice.
 */
final class UploadTime
{
    public function __construct(private readonly Clock $clock) {}

    /** Over, also when the job that ends it has not come by yet. */
    public function isOver(HealthVideoUpload $upload): bool
    {
        return $upload->waiting_since === null && $upload->expires_at <= $this->clock->now();
    }

    /** The end as it is now: while the film waits, the time it has waited so far is added. */
    public function endsAt(HealthVideoUpload $upload): CarbonImmutable
    {
        $waited = $upload->waiting_since === null ? 0 : (int) $upload->waiting_since->diffInMicroseconds($this->clock->now());

        return $upload->expires_at->addMicroseconds(max(0, $waited));
    }

    /** There is no room. The moment is written once; later pieces find it written. */
    public function wait(HealthVideoUpload $upload): void
    {
        $now = $this->now();
        DB::update("UPDATE health_video_uploads SET waiting_since = ?, updated_at = ? WHERE id = ? AND status = 'open' AND waiting_since IS NULL AND expires_at > ?",
            [$now, $now, $upload->id, $now]);
    }

    /** There is room again: for this upload, or for every one that waits. */
    public function goOn(?HealthVideoUpload $upload = null): void
    {
        $now = $this->now();
        DB::update("UPDATE health_video_uploads
               SET expires_at = expires_at + greatest(?::timestamptz - waiting_since, interval '0'), waiting_since = NULL, updated_at = ?
             WHERE status = 'open' AND waiting_since IS NOT NULL AND (?::uuid IS NULL OR id = ?::uuid)", [$now, $now, $upload?->id, $upload?->id]);
    }

    /** Ends every upload whose time is over. */
    public function endOld(): void
    {
        $now = $this->now();
        DB::update("UPDATE health_video_uploads SET status = 'ended', updated_at = ? WHERE status = 'open' AND waiting_since IS NULL AND expires_at <= ?", [$now, $now]);
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s.uP');
    }
}
