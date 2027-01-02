<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\DataRights;

use App\Core\DataRights\PapersOutsideVault;

/** The PDF of every signed version (MakePaper). It goes into the copy (spec/03 section 9.3) and stays as long as its prescription (PrescriptionRecord). */
final readonly class PrescriptionPapers implements PapersOutsideVault
{
    public const string CONDITION = 'EXISTS (SELECT 1 FROM prescription_versions v JOIN prescriptions p ON p.id = v.prescription_id
        WHERE v.pdf_file_id = files.id AND v.signed_at IS NOT NULL AND p.person_id = files.owner_person_id)';

    public function condition(): string
    {
        return self::CONDITION;
    }

    public function goIntoTheCopy(): bool
    {
        return true;
    }
}
