<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Modules\Accounts\Support\LegalHolds;
use Illuminate\Support\Facades\DB;

/**
 * May this application be erased at all? A legal hold on a person whose login has the same phone number stops it (lead, 23
 * Dec 2026): it may be the same human, and an erasure cannot be undone. Whoever asks learns yes or no and nothing else: that
 * a patient account or a hold exists is never shown, logged or put in a notice.
 */
final class ErasureHold
{
    public function __construct(private readonly LegalHolds $holds) {}

    public function blocks(string $userId): bool
    {
        $persons = DB::table('users as mine')->join('users as same', 'same.phone_hash', '=', 'mine.phone_hash')
            ->join('persons as p', 'p.user_id', '=', 'same.id')->where('mine.id', $userId)->pluck('p.id');

        return $persons->contains(fn (mixed $personId): bool => $this->holds->blocks((string) $personId));
    }
}
