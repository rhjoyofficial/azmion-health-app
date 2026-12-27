<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Contracts\ReminderSource;
use Closure;

/** Who answers for a planned reminder, by its `ref_type`. A package binds its own with afterResolving(), as for AskAgain. */
final class ReminderSources
{
    /** @var array<string, Closure(): ReminderSource> */
    private array $sources = [];

    /** @param  Closure(): ReminderSource  $source */
    public function bind(string $refType, Closure $source): void
    {
        $this->sources[$refType] = $source;
    }

    /** Null: nobody answers for it, so it is not told; the caller says so in the log. */
    public function of(string $refType): ?ReminderSource
    {
        return isset($this->sources[$refType]) ? $this->sources[$refType]() : null;
    }
}
