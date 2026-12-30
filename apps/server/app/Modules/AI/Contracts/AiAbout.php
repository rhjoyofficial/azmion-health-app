<?php

declare(strict_types=1);

namespace App\Modules\AI\Contracts;

/** Whom a task is about, as it is at this moment. All empty: about nobody (the try of the office). */
final readonly class AiAbout
{
    public function __construct(
        public ?string $personId = null,
        public ?string $consultId = null,
        public ?string $doctorId = null,
        public ?string $specialityId = null,
    ) {}
}
