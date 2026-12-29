<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Modules\Calls\Models\CallMessage;
use App\Modules\Vault\Support\ConsultPaper;

/**
 * A paper beside a call: who sent it and when stands in the line, the paper itself in the record of the patient.
 * Null: it was removed from there, and only the line is left.
 */
final readonly class SentPaper
{
    public function __construct(public CallMessage $line, public ?ConsultPaper $item) {}
}
