<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Modules\Calls\Contracts\ComplaintBasis;
use App\Modules\Support\Actions\Complaints\ListComplaints;
use App\Modules\Support\Models\Complaint;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What an open complaint about a visit holds back (plan-WP-15 decision 28). The share of the doctor is asked by Payments
 * (SharesHeldByComplaints), the recording by Admin through the contract of Calls (plan-WP-16 decisions 29 and 33).
 */
final class OpenComplaints implements ComplaintBasis
{
    /** Never for a question about money or about the app. */
    private const array NEEDS_RECORDING = ['doctor_conduct', 'prescription', 'privacy', 'no_show', 'other'];

    /** The share of the doctor waits, from the filing until our answer is out. One that the doctor filed holds nothing. */
    public function holdsShareOf(string $bookingId): bool
    {
        return self::ofBooking($bookingId)->whereIn('status', ListComplaints::IN_WORK)->whereNotExists(fn ($own) => $own->selectRaw('1')->from('bookings as b')
            ->join('doctors as d', 'd.id', '=', 'b.doctor_id')->whereColumn('d.user_id', 'complaints.raised_by')->where('b.id', $bookingId))->exists();
    }

    /**
     * The case with which this login may hear the recording: one that they handle and are no party to. With $caseId that case and no
     * other, without it the oldest. Null: none. Whoever opens the recording writes the answer into the log.
     */
    public function recordingBasis(string $userId, string $consultId, ?string $caseId = null): ?string
    {
        return self::aboutRecording($consultId)->where('assigned_to', $userId)->whereIn('status', ListComplaints::IN_WORK)
            ->when($caseId !== null, fn (Builder $one) => $one->whereKey($caseId))
            ->whereRaw('NOT complaint_party(complaints, ?::uuid)', [$userId])->orderBy('id')->first()?->id;
    }

    /** Until it is closed the recording is not deleted. */
    public function keepsRecording(string $consultId): bool
    {
        return self::aboutRecording($consultId)->where('status', '<>', 'closed')->exists();
    }

    /**
     * An SQL condition over one row of another table: a complaint that we work on names the person it is about, or was written by this login
     * (EndOldTalksJob). Never NULL.
     *
     * @param  literal-string  $person  the column with the person id and its table, written in the code, never input
     * @param  literal-string  $login  the column with the user id and its table
     * @return literal-string
     */
    public static function sql(string $person, string $login): string
    {
        return "EXISTS (SELECT 1 FROM complaints case_open WHERE (case_open.person_id = {$person} OR case_open.raised_by = {$login})"
            ." AND case_open.status IN ('".implode("', '", ListComplaints::IN_WORK)."'))";
    }

    /** @return Builder<Complaint> */
    private static function ofBooking(string $bookingId): Builder
    {
        return Complaint::query()->where(fn (Builder $either) => $either->where('booking_id', $bookingId)
            ->orWhereIn('consult_id', DB::table('consults')->select('id')->where('booking_id', $bookingId)));
    }

    /** @return Builder<Complaint> */
    private static function aboutRecording(string $consultId): Builder
    {
        return Complaint::query()->whereIn('category', self::NEEDS_RECORDING)->where(fn (Builder $either) => $either->where('consult_id', $consultId)
            ->orWhereIn('booking_id', DB::table('consults')->select('booking_id')->where('id', $consultId)));
    }
}
