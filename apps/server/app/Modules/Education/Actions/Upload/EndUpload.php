<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Upload;

use App\Modules\Education\Models\HealthVideoUpload;

/**
 * An upload that comes to nothing: its time is over, another film was chosen, or the video is deleted. Call it inside the
 * transaction of that change, with the video row locked. The pieces are not deleted here: there can be 250 of them, so the job that
 * cleans up takes them from every upload that is `ended`.
 */
final class EndUpload
{
    /** Ends the upload of this video that is under way; without one nothing happens. */
    public function ofVideo(string $videoId): void
    {
        HealthVideoUpload::query()->where('video_id', $videoId)->whereIn('status', ['open', 'complete'])->update(['status' => 'ended', 'waiting_since' => null]);
    }
}
