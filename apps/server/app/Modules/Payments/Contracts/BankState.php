<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

enum BankState: string
{
    /** Money was taken. */
    case Valid = 'valid';

    case Failed = 'failed';

    case Cancelled = 'cancelled';

    case Expired = 'expired';

    /** The page was opened and nobody tried. */
    case Unattempted = 'unattempted';

    /** The company does not know the number. */
    case Unknown = 'unknown';
}
