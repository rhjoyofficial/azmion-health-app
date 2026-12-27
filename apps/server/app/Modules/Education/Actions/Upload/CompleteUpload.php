<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Upload;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Models\HealthVideoUpload;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoStates;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The film is whole (plan-WP-23 decision 2): the upload is complete, the video is at work and one run waits for the cutter, all in one
 * transaction or not at all. The cutter finds the run by itself. Said twice, or once more because the answer got lost, it is done once.
 * Only the person the upload belongs to says it: that person promised, in the words that were valid at the opening (TakePiece).
 */
final class CompleteUpload
{
    public function __construct(
        private readonly UploadDoor $door,
        private readonly UploadTime $time,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  string  $ability  UploadDoor::DOCTOR or UploadDoor::STAFF
     *
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 409 `pieces_missing` with `missing`, `upload_ended`, `upload_stopped`, `upload_of_somebody_else`, or what the state of the video says
     */
    public function handle(User $user, string $videoId, string $ability): void
    {
        DB::transaction(function () use ($user, $videoId, $ability): void {
            $video = $this->door->lock($user, $videoId, $ability);
            $upload = HealthVideoUpload::query()->where('video_id', $video->id)->orderByDesc('created_at')->orderByDesc('id')->first();
            if ($upload !== null && in_array($upload->status, ['complete', 'used'], true)) {
                return;
            }
            VideoStates::assertChangeable($video);
            VideoStates::assertMove($video, 'processing');

            // Changed first and looked at after: a late piece and the clean-up wait here, and whoever was faster is seen.
            $isOpen = $upload !== null && HealthVideoUpload::query()->whereKey($upload->id)->where('status', 'open')->where('user_id', $user->id)
                ->update(['status' => 'complete', 'waiting_since' => null]) === 1;
            if (! $isOpen) {
                $isOfAnother = $upload !== null && $upload->status === 'open' && $upload->user_id !== $user->id && ! $this->time->isOver($upload);
                throw VideoProblem::of($isOfAnother ? 'upload_of_somebody_else' : $this->time->whyClosed($upload));
            }
            $missing = $this->missing($upload);
            if ($missing !== []) {
                // Time that ran out matters only while something is missing.
                throw $this->time->isOver($upload) ? VideoProblem::of('upload_ended') : VideoProblem::of('pieces_missing', facts: ['missing' => $missing]);
            }

            $before = $video->status;
            $video->update(['status' => 'processing', 'fail_code' => null]);
            HealthVideoRun::query()->create(['video_id' => $video->id, 'status' => 'waiting', 'tries' => 0]);
            $this->audit->audit('video.film_arrived', $video, ['status' => $before], ['status' => 'processing']);
        }, 2);
    }

    /** @return list<int> the numbers without a piece of the right size */
    private function missing(HealthVideoUpload $upload): array
    {
        $there = DB::table('health_video_upload_pieces')->where('upload_id', $upload->id)->pluck('size_bytes', 'number');

        return array_values(array_filter(range(1, $upload->pieces), fn (int $number): bool => $there->get($number) !== TakePiece::sizeOf($upload, $number)));
    }
}
