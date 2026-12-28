<?php

declare(strict_types=1);

namespace App\Modules\Payments\DataRights;

use App\Core\DataRights\ErasureBlocker;
use Illuminate\Support\Facades\DB;

/** Nobody is deleted while something is still to be paid for them or by them (plan-WP-13 decision 48). */
final class OpenDueBlocker implements ErasureBlocker
{
    public const string WORD = 'open_due';

    public function blocks(string $personId): ?string
    {
        return DB::table('patient_dues')->where('status', 'open')
            ->where(static fn ($query) => $query->where('person_id', $personId)->orWhereIn('payer_user_id', DB::table('persons')->select('user_id')->where('id', $personId)->whereNotNull('user_id')))
            ->exists() ? self::WORD : null;
    }
}
