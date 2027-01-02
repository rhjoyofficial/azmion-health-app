<?php

declare(strict_types=1);

namespace App\Core\Sheets;

use App\Core\Time\Clock;
use Closure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use UnexpectedValueException;

/**
 * The folder in which a table is written, for as long as that takes (plan-WP-24, D23). It may hold whole account numbers in plain text, and a
 * process that is killed (time, memory, a restart) cleans nothing up: `sweep()` does it for that one, every hour and before each list for the
 * bank, so also on a web server that shares no disk with the workers.
 */
final readonly class SheetFolder
{
    /** Longer than any job or request may run. */
    private const int HOURS = 1;

    /** report-<uuid> and bank-list-<uuid>; the uuid (version 7) says when it was made. */
    private const string NAME = '/^(?:report|bank-list)-([0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12})$/D';

    public function __construct(private Clock $clock) {}

    /**
     * @template T
     *
     * @param  'report'|'bank-list'  $kind
     * @param  Closure(string): T  $write  gets the folder
     * @return T
     */
    public function during(string $kind, Closure $write): mixed
    {
        $folder = self::parent()."/{$kind}-".strtolower((string) Str::uuid7($this->clock->now()));
        // Forced: another process may make our folder at the same moment.
        File::makeDirectory($folder, 0700, true, true);
        try {
            return $write($folder);
        } finally {
            File::deleteDirectory($folder);
        }
    }

    /** Takes away what is left of killed processes: only these names, only directly in our folder, and behind no link. */
    public function sweep(): void
    {
        $before = $this->clock->now()->subHours(self::HOURS)->getTimestampMs();
        foreach (is_dir(self::parent()) ? scandir(self::parent()) ?: [] : [] as $name) {
            $folder = self::parent().'/'.$name;
            if (preg_match(self::NAME, $name, $found) !== 1 || self::madeAt($found[1]) >= $before || is_link($folder) || ! is_dir($folder)) {
                continue;
            }
            try {
                File::deleteDirectory($folder);
            } catch (UnexpectedValueException) {
                // Another sweep has taken it at the same moment.
            }
            clearstatcache();
            is_dir($folder) && Log::error('sheets: an old folder could not be taken away', ['folder' => $name]);
        }
    }

    /** The first 48 bits of a uuid 7 are the milliseconds since 1970. */
    private static function madeAt(string $uuid): int
    {
        return (int) hexdec(substr(str_replace('-', '', $uuid), 0, 12));
    }

    private static function parent(): string
    {
        return (string) config('sheets.folder');
    }
}
