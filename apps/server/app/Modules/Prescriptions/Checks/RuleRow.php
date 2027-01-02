<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

/** One row of the active medicine rules (spec/08 3.4): for a content by its name, or for one medicine. */
final readonly class RuleRow
{
    /** @param  array<string, mixed>  $when */
    public function __construct(
        public string $id,
        public ?string $content,
        public ?string $medicineId,
        public string $tag,
        public array $when,
        public string $outcome,
        public ?string $reasonEn,
        public ?string $reasonBn,
    ) {}
}
