<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The answer a consent row stands for, in the words people read: `given`, `withdrawn` or `not_given`. An optional box left
 * empty is stored as `withdrawn` (spec/02 knows two actions, and the row is evidence that never changes), but nobody can
 * take back what they never gave: until the person has given that text once, a no is `not_given`. Every page, the app, the
 * staff log and the copy of the data ask here; the rules about what is allowed read the stored action and stay as they are.
 */
final class ConsentAnswers
{
    /**
     * Of these rows, the ones that say no with no earlier yes of the same person on the same text (any version of it, also
     * for one purpose alone). A row about one thing (the end of a caregiver link) ends what was there, so it is never one of
     * them. One query for all.
     *
     * @param  list<string>  $recordIds
     * @return array<string, true> row id => true
     */
    public function notGiven(array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }
        $ids = DB::table('consent_records as r')->join('consent_documents as d', 'd.id', '=', 'r.consent_document_id')
            ->whereIn('r.id', $recordIds)->where('r.action', 'withdrawn')->whereNull('r.target_type')
            ->whereNotExists(fn (Builder $given): Builder => $given->from('consent_records as g')->join('consent_documents as gd', 'gd.id', '=', 'g.consent_document_id')
                ->whereColumn('g.person_id', 'r.person_id')->whereColumn('gd.key', 'd.key')->where('g.action', 'given')
                ->whereRaw('(g.recorded_at, g.id) < (r.recorded_at, r.id)'))
            ->pluck('r.id')->all();

        return array_fill_keys(array_map(strval(...), $ids), true);
    }

    /**
     * Which of the two sign-up texts this person has never given, in any version.
     *
     * @return array{required: bool, optional: bool}
     */
    public function neverGiven(string $personId): array
    {
        $given = DB::table('consent_records as r')->join('consent_documents as d', 'd.id', '=', 'r.consent_document_id')
            ->where('r.person_id', $personId)->where('r.action', 'given')->whereIn('d.key', ['signup_required', 'signup_optional'])
            ->distinct()->pluck('d.key')->all();

        return ['required' => ! in_array('signup_required', $given, true), 'optional' => ! in_array('signup_optional', $given, true)];
    }
}
