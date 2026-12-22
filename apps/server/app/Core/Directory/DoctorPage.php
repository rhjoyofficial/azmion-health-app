<?php

declare(strict_types=1);

namespace App\Core\Directory;

use InvalidArgumentException;

/**
 * One page of the public doctor list (PublicDoctorDirectory::list): the cards in the contract's order and the two
 * cursors. A cursor is an opaque string; null means there is no page on that side.
 */
final readonly class DoctorPage
{
    /** @param  list<DoctorCard>  $items */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public ?string $prevCursor,
    ) {
        if (count($items) > PublicDoctorDirectory::MAX_LIMIT) {
            throw new InvalidArgumentException('DoctorPage: a page holds at most '.PublicDoctorDirectory::MAX_LIMIT.' cards.');
        }
        /** @var mixed $item the types above are a promise of the caller; PHP itself does not hold a list to them */
        foreach ($items as $item) {
            if (! $item instanceof DoctorCard) {
                throw new InvalidArgumentException('DoctorPage: items are DoctorCard objects.');
            }
        }
        if ($nextCursor === '' || $prevCursor === '') {
            throw new InvalidArgumentException('DoctorPage: a cursor is a non-empty string, or null.');
        }
    }

    /** The page of a directory with no doctor in it. */
    public static function empty(): self
    {
        return new self([], null, null);
    }
}
