<?php

declare(strict_types=1);

namespace App\Modules\Admin\Reports;

use RuntimeException;

/** A file that is not made, with the word that says why (`reports.failed.<reason>`). */
final class ReportRefused extends RuntimeException
{
    public const string RIGHT_GONE = 'right_gone';

    public const string TOO_MANY_ROWS = 'too_many_rows';

    public const string SUMS_DIFFER = 'sums_differ';

    /** It broke, twice. */
    public const string UNEXPECTED = 'unexpected';

    /** Its worker died, or it waited for so long that nobody still waits for it. */
    public const string STOPPED = 'stopped';

    public function __construct(public readonly string $reason, string $about = '')
    {
        parent::__construct($about === '' ? $reason : "{$reason}: {$about}");
    }
}
