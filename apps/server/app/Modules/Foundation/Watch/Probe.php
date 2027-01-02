<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Watch;

/** What one service answered. */
final readonly class Probe
{
    /** @param  string|null  $fault  null: it is well */
    public function __construct(public ?string $fault = null, public ?int $milliseconds = null) {}
}
