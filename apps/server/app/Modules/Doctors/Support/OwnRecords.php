<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Models\User;
use App\Modules\Foundation\Support\StaffBmdcReader;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The doctor rows that are the reader's own, for a whole list in one question: the same three comparisons as NotSelfRule
 * (the login, the phone number, the BMDC number of the staff profile), which decides for one row. A test holds the two
 * together. A page of a list hides from the reader who reviews them; it never hides the row.
 */
final class OwnRecords
{
    public function __construct(private readonly StaffBmdcReader $staff) {}

    /** The ids, as a sub-query. */
    public function query(User $reader): Builder
    {
        $key = $this->staff->keyFor($reader);

        return DB::table('doctors as own')->join('users as own_login', 'own_login.id', '=', 'own.user_id')->select('own.id')
            ->where(fn (Builder $same) => $same->where('own.user_id', $reader->id)
                ->orWhereRaw('own_login.phone_hash = (SELECT r.phone_hash FROM users r WHERE r.id = ?)', [$reader->id])
                ->when($key !== null, fn (Builder $q) => $q->orWhere('own.bmdc_number_key', $key)));
    }

    /**
     * @param  list<string>  $doctorIds
     * @return list<string> those of them that are the reader's own
     */
    public function among(User $reader, array $doctorIds): array
    {
        return $doctorIds === [] ? [] : array_values($this->query($reader)->whereIn('own.id', $doctorIds)->pluck('id')->all());
    }
}
