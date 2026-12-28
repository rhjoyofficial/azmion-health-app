<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Contracts\ReminderSource;
use Closure;

/**
 * Who answers for a planned reminder, by its `ref_type`. A package binds its own with afterResolving(), and the same word in AskAgain:
 * without that its notice stands in the app and its SMS is not sent (`message.nobody_to_ask`).
 */
final class ReminderSources
{
    /** @var array<string, Closure(): ReminderSource> */
    private array $sources = [];

    /** @param  Closure(): ReminderSource  $source */
    public function bind(string $refType, Closure $source): void
    {
        $this->sources[$refType] = $source;
    }

    /** @return list<string> every `ref_type` that is bound; AskedAgainTest demands an answer in AskAgain for each */
    public function types(): array
    {
        return array_keys($this->sources);
    }

    /** Null: nobody answers for it, so it is not told; the caller says so in the log. */
    public function of(string $refType): ?ReminderSource
    {
        return isset($this->sources[$refType]) ? $this->sources[$refType]() : null;
    }
}
