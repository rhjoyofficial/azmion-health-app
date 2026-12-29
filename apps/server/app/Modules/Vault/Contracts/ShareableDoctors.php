<?php

declare(strict_types=1);

namespace App\Modules\Vault\Contracts;

/**
 * The doctors a person can share a paper with (plan-WP-18 decision 40). Not the public directory of the website: that is
 * App\Core\Directory\PublicDoctorDirectory, whose default knows no doctor. Until WP-10 or WP-11 binds this contract to
 * it, TableDoctorDirectory answers from the table `doctors`.
 *
 * Only an approved doctor is ever in an answer. While sample mode is on these are the sample doctors and no real one, while it
 * is off the real ones and no sample: a sample paper never goes to a real doctor.
 */
interface ShareableDoctors
{
    /**
     * Doctors whose name holds these words, by name. $q is plain text, never a pattern.
     *
     * @return list<ShareableDoctor>
     */
    public function search(string $q, int $limit): array;

    /** One doctor, or null: unknown, no longer approved and "not an id" answer alike. */
    public function find(string $doctorId): ?ShareableDoctor;
}
