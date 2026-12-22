<?php

declare(strict_types=1);

namespace App\Core\Directory;

use InvalidArgumentException;

/**
 * The fail-closed default of PublicDoctorDirectory (bound with bindIf in CoreServiceProvider): no doctor is public
 * until the Doctors module binds its adapter. The website then says "the doctor list is being prepared", a profile
 * address is its common 404, the home strip is hidden and the sitemap lists no doctor. No query, no fixture doctor.
 */
final class EmptyDoctorDirectory implements PublicDoctorDirectory
{
    public function list(DoctorFilters $filters, string $locale, ?string $cursor, int $limit): DoctorPage
    {
        if ($limit < self::MIN_LIMIT || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('PublicDoctorDirectory: limit is '.self::MIN_LIMIT.' to '.self::MAX_LIMIT.", got {$limit}.");
        }

        // Every cursor, crafted or not, answers the first page: the empty one.
        return DoctorPage::empty();
    }

    public function find(string $idOrSlug, string $locale): ?DoctorProfile
    {
        return null;
    }

    public function options(string $locale): DirectoryOptions
    {
        return DirectoryOptions::none();
    }

    /** @return list<string> */
    public function publicIds(): iterable
    {
        return [];
    }
}
