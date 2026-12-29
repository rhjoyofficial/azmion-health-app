<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Upload;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Education\Models\HealthVideoUpload;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The end of an upload (plan-WP-23 decisions 1 and 4). While the store has no room the film waits: that time does not count, and it is
 * added to the end when a piece is taken again. Each change is one statement, so two requests cannot add it twice.
 *
 * Waiting has an end too: `videos.upload_hours` in one go. What waits holds its pieces, and must not be what keeps the disk full.
 */
final class UploadTime
{
    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
    ) {}

    /** Over, also when the job that ends it has not come by yet. */
    public function isOver(HealthVideoUpload $upload): bool
    {
        return $upload->waiting_since === null ? $upload->expires_at <= $this->clock->now() : $upload->waiting_since <= $this->waitsSince();
    }

    /** Why nothing goes into this upload any more: its time is over, or somebody threw it away. @return 'upload_ended'|'upload_stopped' */
    public function whyClosed(?HealthVideoUpload $upload): string
    {
        return $upload !== null && $this->isOver($upload) ? 'upload_ended' : 'upload_stopped';
    }

    /**
     * The same question for many: the open uploads whose time is not over.
     *
     * @param  Builder<HealthVideoUpload>  $uploads
     * @return Builder<HealthVideoUpload>
     */
    public function running(Builder $uploads): Builder
    {
        return $uploads->where('status', 'open')->where(fn (Builder $query) => $query->where('waiting_since', '>', $this->waitsSince())
            ->orWhere(fn (Builder $query) => $query->whereNull('waiting_since')->where('expires_at', '>', $this->clock->now())));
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

    /** There is room again: for this upload, or for every one that waits. One that waited too long is not brought back. */
    public function goOn(?HealthVideoUpload $upload = null): void
    {
        $now = $this->now();
        DB::update("UPDATE health_video_uploads
               SET expires_at = expires_at + greatest(?::timestamptz - waiting_since, interval '0'), waiting_since = NULL, updated_at = ?
             WHERE status = 'open' AND waiting_since > ? AND (?::uuid IS NULL OR id = ?::uuid)", [$now, $now, self::text($this->waitsSince()), $upload?->id, $upload?->id]);
    }

    /** Ends every upload whose time is over. */
    public function endOld(): void
    {
        $now = $this->now();
        DB::update("UPDATE health_video_uploads SET status = 'ended', waiting_since = NULL, updated_at = ?
             WHERE status = 'open' AND ((waiting_since IS NULL AND expires_at <= ?) OR waiting_since <= ?)", [$now, $now, self::text($this->waitsSince())]);
    }

    /** The month of `videos.uploads_per_month` began at this moment: the first of the month, 00:00 in Dhaka. */
    public function monthStart(): CarbonImmutable
    {
        return DhakaTime::dayStart(substr(DhakaTime::date($this->clock->now()), 0, 8).'01');
    }

    /** An upload whose video was deleted counted until the end of its month. Now nothing needs it; its pieces go with their files. */
    public function forgetOld(): void
    {
        DB::delete('DELETE FROM health_video_uploads WHERE video_id IS NULL AND created_at < ?', [self::text($this->monthStart())]);
    }

    /** Whoever has waited since this moment, or longer, has waited too long. */
    private function waitsSince(): CarbonImmutable
    {
        return $this->clock->now()->subHours($this->settings->int('videos.upload_hours'));
    }

    private function now(): string
    {
        return self::text($this->clock->now());
    }

    private static function text(CarbonImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s.uP');
    }
}
