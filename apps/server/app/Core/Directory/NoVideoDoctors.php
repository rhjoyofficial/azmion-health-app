<?php

declare(strict_types=1);

namespace App\Core\Directory;

/** The answer until a module binds VideoDoctors: no doctor may be booked, so no doctor's video is shown. */
final class NoVideoDoctors implements VideoDoctors
{
    public function visible(): array
    {
        return ['false', []];
    }

    public function named(array $doctorIds, string $locale): array
    {
        return [];
    }
}
