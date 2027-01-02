<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * For a test that takes older migrations back and puts them in again. Package 25h changed the text of guards that those migrations write, so it goes
 * first and comes back last, as in a real rollback.
 */
final class DatabaseHardening
{
    public static function off(): void
    {
        foreach (array_reverse(self::files()) as $file) {
            (require $file)->down();
        }
    }

    public static function on(): void
    {
        foreach (self::files() as $file) {
            (require $file)->up();
        }
    }

    /** @return list<string> the oldest first */
    private static function files(): array
    {
        return glob(database_path('migrations/2026_12_31_02505*.php')) ?: [];
    }
}
