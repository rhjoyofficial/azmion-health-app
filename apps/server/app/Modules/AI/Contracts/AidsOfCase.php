<?php

declare(strict_types=1);

namespace App\Modules\AI\Contracts;

use App\Models\User;
use App\Modules\Calls\Enums\CaseKind;

/** The link on the page of a case to what the AI wrote about its consult (plan-WP-20 decision 24). That page asks everything again, and a reason too. */
interface AidsOfCase
{
    /** Null: this reader may not open it with this case, so nothing is said of it. */
    public function linkFor(User $reader, CaseKind $kind, string $caseId, ?string $consultId, ?string $bookingId = null): ?string;
}
