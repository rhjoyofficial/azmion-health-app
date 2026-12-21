<?php

declare(strict_types=1);

namespace App\Core\RuleSets;

use DomainException;

/**
 * A CSV import that wrote nothing (plan-WP-09 decision 20, AD-25): a problem with the whole file (size, header, line
 * count; `lines` empty) or problems on its lines. `lines` holds the first 100 bad lines, each with its line number in
 * the file (the header is line 1) and its messages; `total` counts every bad line.
 */
final class RuleSetImportFailed extends DomainException
{
    /** How many bad lines are listed; the rest are only counted. */
    public const int LISTED = 100;

    /** @param  list<array{line: int, messages: list<string>}>  $lines */
    public function __construct(string $message, public readonly array $lines = [], public readonly int $total = 0)
    {
        parent::__construct($message);
    }
}
