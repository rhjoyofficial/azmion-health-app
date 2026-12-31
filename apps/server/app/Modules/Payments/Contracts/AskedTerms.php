<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/** One request for a second person, as the module sees it that owns what is asked for. */
final readonly class AskedTerms
{
    /** @param  array<string, mixed>  $payload  what exactly is asked for */
    public function __construct(public string $id, public string $kind, public string $subjectId, public array $payload) {}
}
