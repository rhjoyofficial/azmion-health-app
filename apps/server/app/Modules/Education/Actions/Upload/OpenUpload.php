<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Upload;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoUpload;
use App\Modules\Education\Support\FilmRoom;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoPromises;
use App\Modules\Education\Support\VideoStates;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Opens the upload of a film, or gives the one that is open (plan-WP-23 decisions 1, 2 and 4). Going on after a break is the normal
 * case: a film of the same size gets the open upload again, and nothing else is asked, no limit and no room. The promises of a
 * company film belong to one person, one wording and one film, so they are asked again when one of these is not certain.
 */
final class OpenUpload
{
    /** The endings of the old phones, refused with words of their own. */
    private const array OLD_PHONE = ['3gp', '3g2'];

    private const array TAKEN = ['mp4', 'mov'];

    public function __construct(
        private readonly UploadDoor $door,
        private readonly UploadTime $time,
        private readonly EndUpload $end,
        private readonly FilmRoom $room,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string  $ability  UploadDoor::DOCTOR or UploadDoor::STAFF
     * @param  array<array-key, mixed>  $given  the promises of a company film; a doctor gives them when the video is sent
     *
     * @throws ModelNotFoundException 404
     * @throws VideoProblem
     */
    public function handle(User $user, string $videoId, string $ability, int $sizeBytes, string $extension, array $given = [], ?string $wordingVersion = null): HealthVideoUpload
    {
        return DB::transaction(function () use ($user, $videoId, $ability, $sizeBytes, $extension, $given, $wordingVersion): HealthVideoUpload {
            $video = $this->door->lock($user, $videoId, $ability);
            VideoStates::assertChangeable($video);

            $open = HealthVideoUpload::query()->where('video_id', $video->id)->where('status', 'open')->first();
            $isStaff = $ability === UploadDoor::STAFF;
            if ($open !== null && ! $this->time->isOver($open)) {
                if ($open->size_bytes !== $sizeBytes) {
                    throw VideoProblem::of('upload_running');
                }
                if ($isStaff && ! self::isPromised($open, $user)) {
                    $this->promiseAgain($open, $user, $video, $given, $wordingVersion);
                }

                return $open;
            }

            $this->assertTakesAFilm($video);
            $this->assertKind($sizeBytes, $extension);
            if ($isStaff) {
                self::assertPromised($given, $wordingVersion);
            }
            // What is left of an earlier film: its time is over, or it failed before it was stored.
            $this->end->ofVideo($video->id);
            $this->assertPersonMay($user, $video, $ability);
            $this->room->assertTakes($sizeBytes);

            $now = $this->clock->now();

            return HealthVideoUpload::query()->create([
                'video_id' => $video->id, 'user_id' => $user->id, 'size_bytes' => $sizeBytes, 'piece_bytes' => HealthVideoUpload::PIECE_BYTES,
                'pieces' => intdiv($sizeBytes + HealthVideoUpload::PIECE_BYTES - 1, HealthVideoUpload::PIECE_BYTES), 'status' => 'open',
                'expires_at' => $now->addHours($this->settings->int('videos.upload_hours')),
                'wording_version' => $isStaff ? $wordingVersion : null, 'promised_at' => $isStaff ? $now : null,
            ]);
        }, 2);
    }

    /** The same person, the words of today, and pieces: the page compares them, so it is the film that was promised. */
    private static function isPromised(HealthVideoUpload $open, User $user): bool
    {
        return $open->user_id === $user->id && $open->wording_version === VideoPromises::VERSION && $open->arrived()->exists();
    }

    /**
     * @param  array<array-key, mixed>  $given
     *
     * @throws VideoProblem
     */
    private static function assertPromised(array $given, ?string $wordingVersion): void
    {
        // Without a version no words were shown, so nothing was promised.
        VideoPromises::assertGiven($wordingVersion === null ? [] : $given, $wordingVersion ?? VideoPromises::VERSION);
    }

    /**
     * What has arrived stays, and so does its time. Another person takes the upload over, within the numbers of that person.
     *
     * @param  array<array-key, mixed>  $given
     *
     * @throws VideoProblem
     */
    private function promiseAgain(HealthVideoUpload $open, User $user, HealthVideo $video, array $given, ?string $wordingVersion): void
    {
        self::assertPromised($given, $wordingVersion);
        if ($open->user_id !== $user->id) {
            $this->assertPersonMay($user, $video, UploadDoor::STAFF);
        }
        $open->update(['user_id' => $user->id, 'wording_version' => $wordingVersion, 'promised_at' => $this->clock->now()]);
    }

    /** With an original in the store the cutter would take that one again: there it is "try again" or "another film". */
    private function assertTakesAFilm(HealthVideo $video): void
    {
        VideoStates::assertMove($video, 'processing');
        if ($video->status === 'failed' && $video->source_file_id !== null) {
            throw VideoProblem::of('video_state_changed');
        }
    }

    private function assertKind(int $sizeBytes, string $extension): void
    {
        $extension = strtolower($extension);
        if (in_array($extension, self::OLD_PHONE, true)) {
            throw VideoProblem::of('kind_not_taken', 'extension');
        }
        if (! in_array($extension, self::TAKEN, true)) {
            throw VideoProblem::of('not_a_film', 'extension');
        }
        if ($sizeBytes > $this->settings->int('videos.max_upload_mb') * 1024 ** 2) {
            throw VideoProblem::of('video_too_large', 'size_bytes');
        }
    }

    /** The numbers of one person, counted with the row of the login held: two videos opened at one moment see each other. */
    private function assertPersonMay(User $user, HealthVideo $video, string $ability): void
    {
        DB::update('UPDATE users SET updated_at = updated_at WHERE id = ?', [$user->id]);
        $now = $this->clock->now();

        // An upload whose time is over does not count, also when the job that ends it has not come by yet.
        $isRunning = HealthVideoUpload::query()->where('user_id', $user->id)->where('status', 'open')
            ->where(fn ($query) => $query->whereNotNull('waiting_since')->orWhere('expires_at', '>', $now))->exists();
        if ($isRunning) {
            throw VideoProblem::of('upload_running');
        }

        $others = HealthVideo::query()->where('uploaded_by', $user->id)->whereKeyNot($video->id)->whereIn('status', VideoStates::UNFINISHED)->count();
        if ($others >= $this->settings->int('videos.unfinished_per_person')) {
            throw VideoProblem::of('too_many_unfinished');
        }

        if ($ability === UploadDoor::DOCTOR) {
            $thisMonth = HealthVideoUpload::query()->where('user_id', $user->id)->where('created_at', '>=', self::monthStart($now))->count();
            if ($thisMonth >= $this->settings->int('videos.uploads_per_month')) {
                throw VideoProblem::of('monthly_limit');
            }
        }
    }

    private static function monthStart(CarbonImmutable $now): CarbonImmutable
    {
        return DhakaTime::dayStart(substr(DhakaTime::date($now), 0, 8).'01');
    }
}
