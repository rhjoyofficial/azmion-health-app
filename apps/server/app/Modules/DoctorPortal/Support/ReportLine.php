<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use Carbon\CarbonImmutable;

/** One line of a report: a note, a paper of the record by its file, the answer of the doctor, or "a visit is offered". */
final readonly class ReportLine
{
    public function __construct(
        public string $side,
        public ?string $text,
        public ?string $fileId,
        public ?string $doctorName,
        public ?string $doctorNumber,
        public CarbonImmutable $sentAt,
    ) {}
}
