<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Time\Clock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What the text said that a caregiver link was agreed to on (plan-WP-08 decision 48 as corrected on 25 Dec 2026). The scope of a link
 * says what was ticked; this says whether the words above the tick named a thing. The consent row of the link is asked, never the
 * text that is published today, so an agreement does not grow when the text does. A link without such a row was agreed to on no
 * words we can show, so it covers nothing. The way to more is a new invitation.
 */
final class CaregiverAgreement
{
    /** The form and the voice recording a patient gives to the doctor of a consult. */
    public const string CONSULT_FORM = 'consult_form';

    public function __construct(private readonly Clock $clock) {}

    /** Does the live link of these two people cover this? It does not ask for a scope: PersonAccess does. */
    public function covers(string $caregiverUserId, string $personId, string $purpose): bool
    {
        return $this->agreed($purpose)->where('l.person_id', $personId)->where('l.caregiver_user_id', $caregiverUserId)->where('l.status', 'active')
            ->where(fn (Builder $end) => $end->whereNull('l.valid_until')->orWhere('l.valid_until', '>', $this->clock->now()))->exists();
    }

    /**
     * Of these links, the ones that cover it: one question for a whole list.
     *
     * @param  array<array-key, string>  $linkIds
     * @return array<string, true> by link
     */
    public function among(array $linkIds, string $purpose): array
    {
        return array_fill_keys(array_map(strval(...), $this->agreed($purpose)->whereIn('l.id', array_values($linkIds))->pluck('l.id')->all()), true);
    }

    private function agreed(string $purpose): Builder
    {
        return DB::table('caregiver_links as l')->whereExists(fn (Builder $given) => $given->selectRaw('1')
            ->from('consent_records as r')->join('consent_documents as d', 'd.id', '=', 'r.consent_document_id')
            ->whereColumn('r.person_id', 'l.person_id')->where('r.target_type', 'caregiver_link')->whereColumn('r.target_id', 'l.id')
            ->where('r.action', 'given')->where('d.key', 'caregiver_link')->whereRaw('? = ANY (d.purposes)', [$purpose]));
    }
}
