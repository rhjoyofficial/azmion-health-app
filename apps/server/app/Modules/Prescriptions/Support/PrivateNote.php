<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Prescriptions\Models\PrescriptionPrivateConflict;

/** One note for somebody who may see both medicines. */
final readonly class PrivateNote
{
    private function __construct(
        public string $id, public string $itemId, public string $medicine, public string $hiddenMedicine, public bool $isSerious, public bool $isRead, public bool $isShownToDoctor,
    ) {}

    public static function of(PrescriptionPrivateConflict $row): self
    {
        return new self($row->id, $row->item_id, (string) $row->getAttribute('line_name'), (string) $row->getAttribute('other_name'),
            $row->serious, $row->read_at !== null, $row->shown_to_doctor_at !== null);
    }
}
