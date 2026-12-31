<?php

declare(strict_types=1);

namespace App\Core\Reports;

use App\Models\User;

/** One question to a report: the same one makes the page and the file. */
final readonly class Ask
{
    /** @param  array<string, string>  $only  Part value => which one */
    public function __construct(public User $by, public Sight $sight, public Span $span, public array $only = []) {}
}
