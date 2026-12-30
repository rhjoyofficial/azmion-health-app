<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Complaints;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Support\Actions\Alarm\SeeAlarm;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Support\ComplaintHistory;
use App\Modules\Support\Support\ComplaintNews;
use App\Modules\Support\Support\OurLinks;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Support\Facades\DB;

/**
 * What the person reads from us (plan-WP-15 decisions 27 and 29): a word on the way, and the answer that ends the work. Whoever answers has
 * read the case, so a danger word that the page showed counts as seen; while a newer one waits, nothing is sent.
 */
final class ReplyToComplaint
{
    /** Here the answer says something about the work of the doctor, so the doctor is asked first. */
    private const array ABOUT_THEIR_WORK = ['doctor_conduct', 'prescription', 'no_show'];

    public function __construct(
        private readonly DeskCase $cases,
        private readonly SeeAlarm $seen,
        private readonly ComplaintHistory $history,
        private readonly ComplaintNews $news,
        private readonly Clock $clock,
    ) {}

    /** @param  string|null  $shown  SeeAlarm::stateOf() as the page had it @throws SupportProblem */
    public function reply(User $staff, string $id, string $words, ?string $shown): void
    {
        OurLinks::check($words);
        DB::transaction(function () use ($staff, $id, $words, $shown): void {
            $complaint = $this->cases->handled($staff, $id);
            $this->seen->mark($staff, $complaint, $shown);
            $this->history->step($complaint, $staff->id, [
                'first_reply_at' => $complaint->first_reply_at ?? $this->clock->now(),
                ...(in_array($complaint->status, ['open', 'acknowledged'], true) ? ['status' => 'investigating'] : []),
            ], $words, true);
            $this->news->answered($complaint);
        }, 3);
    }

    /**
     * Our answer. For a complaint of the contact page nobody outside is told: a person of ours calls or writes, and $words says when.
     *
     * @param  bool  $withoutDoctor  the page has said that the doctor was not heard, and the handler goes on
     *
     * @throws SupportProblem
     */
    public function resolve(User $staff, string $id, string $words, ?string $shown, bool $withoutDoctor): void
    {
        OurLinks::check($words);
        DB::transaction(function () use ($staff, $id, $words, $shown, $withoutDoctor): void {
            $complaint = $this->cases->handled($staff, $id);
            if (! $withoutDoctor && ! $this->isDoctorHeard($complaint)) {
                throw new SupportProblem('doctor_not_heard', 409, 'without_doctor');
            }
            $this->seen->mark($staff, $complaint, $shown);
            $now = $this->clock->now();
            $this->history->step($complaint, $staff->id, [
                'status' => 'resolved', 'resolution_enc' => $words, 'resolved_at' => $now, 'first_reply_at' => $complaint->first_reply_at ?? $now,
            ], $words, true);
            $this->news->answered($complaint);
        }, 3);
    }

    /** They have answered, or had their days for it; or there is nothing to ask a doctor. */
    public function isDoctorHeard(Complaint $complaint): bool
    {
        return $complaint->about_doctor_id === null || ! in_array($complaint->category, self::ABOUT_THEIR_WORK, true)
            || $complaint->statements()->where('doctor_id', $complaint->about_doctor_id)
                ->where(fn ($either) => $either->whereNotNull('answered_at')->orWhere('answer_by', '<=', $this->clock->now()))->exists();
    }
}
