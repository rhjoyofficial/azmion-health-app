<?php

declare(strict_types=1);

namespace App\Modules\Calls\DataRights;

use App\Core\DataRights\ErasureBlocker;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Models\Consult;
use Illuminate\Database\Eloquent\Builder;

/**
 * Nobody is deleted out of a running call, nor while the office still has to say whether a consult was enough: until then the money of it
 * waits, and whoever answers must be able to call the patient (plan-WP-16 decision 11). A consult that only lies ahead is the matter of
 * LiveBookingBlocker.
 */
final class OpenCallBlocker implements ErasureBlocker
{
    public const string WORD = 'open_call';

    public function blocks(string $personId): ?string
    {
        $isOpen = Consult::query()->where('person_id', $personId)
            ->where(static fn (Builder $open) => $open->whereIn('status', ConsultStatus::RUNS)->orWhere(static fn (Builder $asked) => $asked->waitsForAnswer()))->exists();

        return $isOpen ? self::WORD : null;
    }
}
