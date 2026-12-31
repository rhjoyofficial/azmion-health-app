<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Complaints;

use App\Models\User;
use App\Modules\Booking\Support\VisitsToName;
use App\Modules\Support\Events\ComplaintBecameIncident;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Support\ComplaintHistory;
use App\Modules\Support\Support\ComplaintNews;
use App\Modules\Support\Support\ComplaintParties;
use App\Modules\Support\Support\ComplaintReaders;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Support\Facades\DB;

/** The steps of our own people that the person does not read (plan-WP-15 decisions 27 and 30). Each one has its line. */
final class MoveComplaint
{
    public function __construct(
        private readonly DeskCase $cases,
        private readonly ComplaintReaders $readers,
        private readonly VisitsToName $visits,
        private readonly ComplaintHistory $history,
        private readonly ComplaintNews $news,
    ) {}

    /** "I do this one". From a colleague only an admin takes it. @throws SupportProblem */
    public function take(User $staff, string $id): void
    {
        DB::transaction(function () use ($staff, $id): void {
            $complaint = $this->cases->lock($staff, $id);
            DeskCase::notEnded($complaint);
            $this->cases->mayTake($staff, $complaint);
            if ($complaint->assigned_to === $staff->id) {
                return;
            }
            if ($complaint->assigned_to !== null && ! $this->readers->holds($staff, 'ADM')) {
                throw new SupportProblem('complaint_taken');
            }
            $this->history->step($complaint, $staff->id, ['assigned_to' => $staff->id, ...($complaint->status === 'open' ? ['status' => 'acknowledged'] : [])], null, false);
        }, 3);
    }

    /** What we found out, for our people alone. Also after the end. */
    public function note(User $staff, string $id, string $note): void
    {
        DB::transaction(fn () => $this->history->step($this->cases->lock($staff, $id), $staff->id, [], $note, false), 3);
    }

    /**
     * Another topic, and whom of our people it is about. Whoever may not read it any more, or is the one it is about, loses the case.
     *
     * @param  string|null  $aboutUserId  a staff login; null: nobody is named
     *
     * @throws SupportProblem
     */
    public function topic(User $staff, string $id, string $topic, ?string $aboutUserId): void
    {
        $colleague = $aboutUserId === null ? null : User::query()->whereKey($aboutUserId)->where('account_kind', 'staff')->first();
        if ($aboutUserId !== null && $colleague === null) {
            throw new SupportProblem('colleague_unknown', 422, 'about');
        }
        if ($colleague !== null && self::isSame($staff, $colleague->id)) {
            throw new SupportProblem('about_yourself', 409, 'about');
        }
        DB::transaction(function () use ($staff, $id, $topic, $colleague): void {
            $complaint = $this->cases->handled($staff, $id);
            $this->change($complaint, $staff, ['category' => $topic, 'about_user_id' => $colleague?->id]);
        }, 3);
    }

    /** "It is about a treatment": then operations do not read it any more. Only the medical lead or an admin takes the mark away. @throws SupportProblem */
    public function clinical(User $staff, string $id, bool $isClinical): void
    {
        DB::transaction(function () use ($staff, $id, $isClinical): void {
            $complaint = $this->cases->handled($staff, $id);
            if (! $isClinical && ! $this->readers->holds($staff, 'ML', 'ADM')) {
                throw new SupportProblem('lead_only');
            }
            $this->change($complaint, $staff, ['clinical' => $isClinical]);
        }, 3);
    }

    /** The visit is found out later: once, and for good. The page has shown it and asked again. @throws SupportProblem */
    public function addVisit(User $staff, string $id, string $bookingId): void
    {
        DB::transaction(function () use ($staff, $id, $bookingId): void {
            $complaint = $this->cases->lock($staff, $id);
            if (! $this->readers->holds($staff, 'ML', 'ADM')) {
                throw new SupportProblem('lead_only');
            }
            if ($complaint->booking_id !== null || $complaint->consult_id !== null) {
                throw new SupportProblem('visit_there');
            }
            $visit = DB::table('bookings')->where('id', $bookingId)->when($complaint->person_id !== null, fn ($q) => $q->where('person_id', $complaint->person_id))->first(['id', 'doctor_id']);
            if ($visit === null) {
                throw new SupportProblem('visit_unknown', 422, 'visit');
            }
            $doctorLogin = DB::table('doctors')->where('id', $visit->doctor_id)->value('user_id');
            if (self::isSame($staff, $doctorLogin)) {
                throw new SupportProblem('about_yourself', 409, 'visit');
            }
            $handler = $complaint->assigned_to === null ? null : $complaint->assignee()->first();
            $losesHandler = $handler !== null && self::isSame($handler, $doctorLogin);
            $this->history->step($complaint, $staff->id, [
                'booking_id' => $visit->id, 'consult_id' => $this->visits->consultOf($visit->id),
                ...($losesHandler ? ['assigned_to' => null] : []),
            ], null, false);
            if ($losesHandler) {
                $this->news->waits($complaint);
            }
        }, 3);
    }

    /** Hand over to incident: WP-24 goes on with it, our answer to the person stays our work. @throws SupportProblem */
    public function escalate(User $staff, string $id, string $note, string $kind, string $severity): void
    {
        DB::transaction(function () use ($staff, $id, $note, $kind, $severity): void {
            $complaint = $this->cases->handled($staff, $id);
            if ($complaint->status === 'escalated') {
                return;
            }
            $this->history->step($complaint, $staff->id, ['status' => 'escalated'], $note, false);
            $this->news->toAdmins($complaint, ComplaintNews::ESCALATED);
            ComplaintBecameIncident::dispatch($complaint->id, $staff->id, $kind, $severity, $note);
        }, 3);
    }

    /** @param  array<string, mixed>  $change */
    private function change(Complaint $complaint, User $staff, array $change): void
    {
        $roles = ComplaintReaders::roles($change['category'] ?? $complaint->category, $change['clinical'] ?? $complaint->clinical, $complaint->contact_message_id !== null);
        $keeps = $this->readers->holds($staff, ...$roles);
        $this->history->step($complaint, $staff->id, [...$change, ...($keeps ? [] : ['assigned_to' => null])], null, false);
        if (! $keeps) {
            $this->news->waits($complaint);
        }
    }

    private static function isSame(User $one, ?string $otherLogin): bool
    {
        return $otherLogin !== null && ComplaintParties::isSamePerson($one, $otherLogin);
    }
}
