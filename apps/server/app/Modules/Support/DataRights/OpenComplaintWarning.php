<?php

declare(strict_types=1);

namespace App\Modules\Support\DataRights;

use App\Core\DataRights\ErasureWarning;
use App\Modules\Support\Models\Complaint;

/** An open complaint does not stop a deletion, but our answer can not be read afterwards. Only to whoever filed it. */
final class OpenComplaintWarning implements ErasureWarning
{
    public function warns(string $personId, string $loginId): ?string
    {
        return Complaint::query()->where('raised_by', $loginId)->where('person_id', $personId)->where('status', '<>', 'closed')->exists() ? 'open_complaint' : null;
    }
}
