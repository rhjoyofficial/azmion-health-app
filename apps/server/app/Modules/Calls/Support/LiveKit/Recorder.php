<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support\LiveKit;

/**
 * The recorder as our code sees it (plan-WP-16 decisions 21 and 22): one job writes one track of one person into one file, without
 * cutting it anew. Our server starts every job itself; nothing is recorded because a room exists. Never called inside a database
 * transaction, like CallServer.
 */
interface Recorder
{
    /**
     * Begins a job. $path names the file without its ending and holds the id of our row, so a job whose answer got lost is found again.
     *
     * @return string the id of the job
     *
     * @throws CallServerAway no answer, or every recorder is full (`isFull`)
     */
    public function start(string $room, TrackThere $track, string $path): string;

    /** Asks a job to finish: it writes its file to the end. One that has ended already is fine. Never a hard stop. */
    public function stop(string $jobId): void;

    /**
     * Every job of a room, also the ended ones, as long as the call server remembers them. What it says of a job whose recorder died is
     * wrong for good ("ACTIVE", measured): only together with its place in the room does a job run.
     *
     * @return list<RecorderJob>
     */
    public function jobs(string $room): array;
}
