<?php

declare(strict_types=1);

namespace App\Modules\Vault\Contracts;

/** An order that may get a report now, as plain values. Name and age are there for the page alone: the lab compares them with its paper. */
final readonly class ReportOrder
{
    public function __construct(
        public string $id,
        public string $personId,
        public string $number,
        public string $partnerName,
        /** What the paper is called in the record: the tests that were ordered. The lab types no title. */
        public string $title,
        public ?string $personName = null,
        public ?int $personAge = null,
    ) {}
}
