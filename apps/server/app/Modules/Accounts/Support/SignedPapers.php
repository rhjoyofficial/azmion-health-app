<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which consult has a signed note or a signed prescription, and of whom (plan-WP-19 decision 27): a request to correct one of them goes to the
 * doctor who signed. Ids and moments only, never a word of a paper; the tables belong to Calls, Prescriptions and DoctorPortal.
 */
final class SignedPapers
{
    /** The login of the doctor who signed something in the consult with this booking or prescription number of this person; null when there is none. */
    public static function signerOf(string $number, string $personId): ?string
    {
        $number = strtoupper(trim($number));
        $userId = self::ofPerson([$personId])->where(static fn (Builder $by) => $by
            ->whereIn('c.booking_id', DB::table('bookings')->select('id')->where('number', $number))
            ->orWhereIn('c.id', DB::table('prescriptions')->select('consult_id')->where('number', $number)))->value('d.user_id');

        return is_string($userId) ? $userId : null;
    }

    /**
     * The consults of these persons in which this doctor signed something, the newest first.
     *
     * @param  list<string>  $personIds
     * @return array<string, list<array{consultId: string, at: CarbonImmutable}>> by person
     */
    public static function byDoctor(string $doctorUserId, array $personIds): array
    {
        $found = [];
        foreach (self::ofPerson($personIds)->where('d.user_id', $doctorUserId)->orderByDesc('c.created_at')->orderByDesc('c.id')->get(['c.id', 'c.person_id', 'c.created_at']) as $row) {
            $found[(string) $row->person_id][] = ['consultId' => (string) $row->id, 'at' => CarbonImmutable::parse($row->created_at)];
        }

        return $found;
    }

    /** Whether this doctor signed a correction of a paper of this person since then: a next version, never an edit (BR-13). */
    public static function wereCorrected(string $doctorUserId, string $personId, CarbonImmutable $since): bool
    {
        $after = $since->format('Y-m-d H:i:s.uP');

        return self::ofPerson([$personId])->where('d.user_id', $doctorUserId)->where(static fn (Builder $any) => $any
            ->whereExists(static fn (Builder $note) => $note->selectRaw('1')->from('consult_notes as note')->whereColumn('note.consult_id', 'c.id')->where('note.version_no', '>', 1)->where('note.signed_at', '>=', $after))
            ->orWhereExists(static fn (Builder $rx) => $rx->selectRaw('1')->from('prescriptions as rx')->join('prescription_versions as version', 'version.prescription_id', '=', 'rx.id')
                ->whereColumn('rx.consult_id', 'c.id')->where('version.version_no', '>', 1)->where('version.signed_at', '>=', $after)))->exists();
    }

    /** @param  list<string>  $personIds */
    private static function ofPerson(array $personIds): Builder
    {
        return DB::table('consults as c')->join('doctors as d', 'd.id', '=', 'c.doctor_id')->whereIn('c.person_id', $personIds)->where(static fn (Builder $any) => $any
            ->whereExists(static fn (Builder $note) => $note->selectRaw('1')->from('consult_notes as note')->whereColumn('note.consult_id', 'c.id')->whereNotNull('note.signed_at'))
            ->orWhereExists(static fn (Builder $rx) => $rx->selectRaw('1')->from('prescriptions as rx')->join('prescription_versions as version', 'version.prescription_id', '=', 'rx.id')
                ->whereColumn('rx.consult_id', 'c.id')->whereNotNull('version.signed_at')));
    }
}
