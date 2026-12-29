<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Files\FreeRoom;
use App\Core\Settings\SettingsService;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * May a film come in (plan-WP-23 decision 4)? The floor is `videos.min_free_gb`: what stays free for prescriptions and everything
 * else in the same store. An upload and a run ask assertTakes(), every piece asks isAboveFloor().
 */
final class FilmRoom
{
    /** Pieces, original and the film in the folder lie there together for a short time. */
    private const int COPIES = 3;

    private const string LOCK = 'education.film_room';

    public function __construct(
        private readonly FreeRoom $room,
        private readonly SettingsService $settings,
    ) {}

    public function floorBytes(): int
    {
        return $this->settings->int('videos.min_free_gb') * 1024 ** 3;
    }

    public function isAboveFloor(): bool
    {
        $free = $this->room->bytes();

        return $free !== null && $free >= $this->floorBytes();
    }

    /**
     * Room for this film, after everything open uploads may still bring. The question and the writing of the upload or the run stand
     * in ONE transaction: the lock lasts until its end, so of two uploads of one moment the second one counts the first.
     *
     * @param  string|null  $exceptUploadId  the upload this film came with; it does not count twice
     *
     * @throws VideoProblem 503 `storage_low`
     */
    public function assertTakes(int $filmBytes, ?string $exceptUploadId = null): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('FilmRoom::assertTakes() needs the transaction that writes the upload or the run.');
        }
        // Read before the lock: the store may take two seconds to answer.
        $free = $this->room->bytes();
        if ($free === null) {
            throw VideoProblem::storageLow();
        }
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [self::LOCK]);

        if ($free - $this->stillToCome($exceptUploadId) - self::COPIES * $filmBytes < $this->floorBytes()) {
            throw VideoProblem::storageLow();
        }
    }

    /** What the open uploads named and has not arrived. */
    private function stillToCome(?string $exceptUploadId): int
    {
        return (int) DB::scalar(
            "SELECT coalesce(sum(u.size_bytes - coalesce(p.bytes, 0)), 0)
               FROM health_video_uploads u
               LEFT JOIN LATERAL (SELECT sum(size_bytes) AS bytes FROM health_video_upload_pieces WHERE upload_id = u.id) p ON true
              WHERE u.status = 'open' AND u.id IS DISTINCT FROM ?::uuid",
            [$exceptUploadId],
        );
    }
}
