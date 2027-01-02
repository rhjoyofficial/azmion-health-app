<?php

declare(strict_types=1);

namespace Tests\Support;

use DateTimeInterface;
use Illuminate\Database\Events\QueryExecuted;

/**
 * Laravel sends a moment to the database as 'Y-m-d H:i:s', without its zone, and PostgreSQL reads it in the zone of the session, which is
 * UTC. A moment that still stands in Asia/Dhaka is therefore read six hours too late (1 January 2027: a month that began at six in the
 * morning). This keeps every query of a test that was given such a moment; TestCase fails the test at its end, because an exception
 * thrown inside the app could be caught there. The event holds what the app gave, before Laravel writes it as text.
 *
 * It does not see a moment that was made to text before: a text made by hand, or a date of a model, whose cast writes it. The models of the
 * modules are safe there, because ModuleRecord writes the zone with it; those of the audit log and the ledger are not.
 */
trait AsksInUtc
{
    /** @var list<string> */
    private array $notAskedInUtc = [];

    /** What was asked with another zone so far, one text for each query; then the list is empty again. @return list<string> */
    final public function takeNotAskedInUtc(): array
    {
        [$found, $this->notAskedInUtc] = [$this->notAskedInUtc, []];

        return $found;
    }

    private function watchZones(): void
    {
        $this->notAskedInUtc = [];
        // The open connections keep this dispatcher, so a later Event::fake() does not switch the watching off.
        $this->app->make('events')->listen(QueryExecuted::class, function (QueryExecuted $query): void {
            foreach ($query->bindings as $value) {
                if ($value instanceof DateTimeInterface && $value->getOffset() !== 0) {
                    $this->notAskedInUtc[] = $value->format('Y-m-d H:i:s P').' asked at '.self::whoAsked()."\n  ".$query->sql;

                    return;
                }
            }
        });
    }

    /** The first line of the app on the way to the query, or of the test when the test asks itself. */
    private static function whoAsked(): string
    {
        $frames = array_filter(array_map(static fn (array $frame): string => isset($frame['file'], $frame['line'])
            ? str_replace([base_path().DIRECTORY_SEPARATOR, '\\'], ['', '/'], $frame['file']).':'.$frame['line'] : '', debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)));
        $own = static fn (string $folder): ?string => array_find($frames, static fn (string $line): bool => str_starts_with($line, $folder) && ! str_starts_with($line, 'tests/Support/AsksInUtc.php'));

        return $own('app/') ?? $own('database/') ?? $own('tests/Feature/') ?? $own('tests/') ?? 'a line that is not ours';
    }
}
