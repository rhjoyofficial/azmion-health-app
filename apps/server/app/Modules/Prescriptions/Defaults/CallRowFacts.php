<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Defaults;

use App\Modules\Accounts\Support\BirthDate;
use App\Modules\Prescriptions\Contracts\CallFacts;
use App\Modules\Prescriptions\Support\Patient;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Reads the rows of the call as they are; WP-16 may bind its own class over it. A point without a row is open: nobody ticked it. */
final class CallRowFacts implements CallFacts
{
    private const array EVERYBODY = ['said_name_degree', 'confirmed_age_identity'];

    private const string CHILD = 'adult_present_for_child';

    public function __construct(private readonly BirthDate $births) {}

    public function videoSeconds(string $consultId): int
    {
        $seconds = DB::table('consults')->where('id', $consultId)->value('video_seconds');

        return is_int($seconds) ? $seconds : 0;
    }

    public function openPoints(string $consultId): array
    {
        $done = DB::table('consult_checklist_items')->where('consult_id', $consultId)
            ->where(static fn (Builder $q) => $q->whereNotNull('done_at')->orWhere('not_applicable', true))->pluck('item_key')->all();

        return array_values(array_diff([...self::EVERYBODY, ...($this->needsAdult($consultId) ? [self::CHILD] : [])], $done));
    }

    /** Without a birth date: somebody without a login of their own is taken for a child. */
    private function needsAdult(string $consultId): bool
    {
        $personId = DB::table('consults')->where('id', $consultId)->value('person_id');
        $person = is_string($personId) ? Patient::get($personId) : null;

        return $person !== null && ($person->birthDate === null ? $person->userId === null : ! $this->births->hasOwnAccountAge($person->birthDate));
    }
}
