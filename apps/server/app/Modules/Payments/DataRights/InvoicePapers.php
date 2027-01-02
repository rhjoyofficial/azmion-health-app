<?php

declare(strict_types=1);

namespace App\Modules\Payments\DataRights;

use App\Core\DataRights\PapersOutsideVault;

/** The PDF of a receipt or a credit note (RenderPaper). The copy names the paper with its number (MoneyCopy); the file stays as long as the paper. */
final readonly class InvoicePapers implements PapersOutsideVault
{
    public const string CONDITION = 'EXISTS (SELECT 1 FROM invoices i WHERE i.pdf_file_id = files.id AND i.person_id = files.owner_person_id)';

    public function condition(): string
    {
        return self::CONDITION;
    }

    public function goIntoTheCopy(): bool
    {
        return false;
    }
}
