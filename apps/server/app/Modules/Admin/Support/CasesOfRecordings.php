<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Models\QualityReview;
use App\Modules\Calls\Contracts\RecordingBasis;

/** Which case lets staff into the recording of a consult (plan-WP-16 decision 33). */
final class CasesOfRecordings implements RecordingBasis
{
    public function reviewIsOpen(string $consultId): bool
    {
        return QualityReview::query()->where('consult_id', $consultId)->where('status', 'assigned')->exists();
    }
}
