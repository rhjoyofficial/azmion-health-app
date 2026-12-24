<?php

declare(strict_types=1);

namespace App\Core\Directory;

/**
 * What the health videos ask about doctors (plan-WP-23 decision 19). The Doctors module binds the answer; without it no
 * doctor's video is shown (NoVideoDoctors).
 */
interface VideoDoctors
{
    /**
     * "This doctor may be booked now", as a condition over the table `doctors` under the alias `d`, with its values. It is the
     * rule of the public doctor list itself, so a video goes and comes back with its doctor and no job has to run.
     *
     *   [$sql, $values] = $doctors->visible();
     *   $query->whereExists(fn ($q) => $q->from('doctors as d')->whereColumn('d.id', 'health_videos.doctor_id')->whereRaw($sql, $values));
     *
     * @return array{literal-string, list<mixed>}
     */
    public function visible(): array;

    /**
     * The doctors of one page of videos, in one read, whatever their state is now: staff and the doctor see a video that is not
     * shown too. An id nobody knows is not in the answer.
     *
     * @param  list<string>  $doctorIds
     * @return array<string, VideoDoctor> by doctor id
     */
    public function named(array $doctorIds, string $locale): array;
}
