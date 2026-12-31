<?php

declare(strict_types=1);

namespace App\Core\Reports;

/** A number, or one part of it. */
final readonly class Slice
{
    /** @param  array<string, string|null>  $parts  Part value => which one; null: the thing has none */
    public function __construct(public array $parts, public int $value) {}
}
