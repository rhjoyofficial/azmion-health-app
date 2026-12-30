<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Complaints;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Support\Support\ComplaintHistory;
use App\Modules\Support\Support\ComplaintNews;
use App\Modules\Support\Support\ComplaintReaders;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Support\Facades\DB;

/**
 * A question to the doctor, in our own words (plan-WP-15 decision 29). The complaint is never shown. Only the medical lead or an admin
 * may name the visit, because from the visit the doctor knows the patient.
 */
final class AskDoctor
{
    /** Full days to answer, before anything is decided about their work. */
    public const int DAYS = 3;

    public function __construct(
        private readonly DeskCase $cases,
        private readonly ComplaintReaders $readers,
        private readonly ComplaintHistory $history,
        private readonly ComplaintNews $news,
        private readonly Clock $clock,
    ) {}

    /** @throws SupportProblem */
    public function handle(User $staff, string $id, string $question, bool $namesVisit): void
    {
        DB::transaction(function () use ($staff, $id, $question, $namesVisit): void {
            $complaint = $this->cases->handled($staff, $id);
            if ($complaint->about_doctor_id === null) {
                throw new SupportProblem('no_doctor', 409, 'question');
            }
            if ($namesVisit && ! $this->readers->holds($staff, 'ML', 'ADM')) {
                throw new SupportProblem('lead_only', 409, 'names_visit');
            }
            $now = $this->clock->now();
            if ($complaint->statements()->whereNull('answered_at')->where('answer_by', '>', $now)->exists()) {
                throw new SupportProblem('question_waits', 409, 'question');
            }
            $asked = $complaint->statements()->create([
                'doctor_id' => $complaint->about_doctor_id, 'question_enc' => $question, 'names_visit' => $namesVisit, 'asked_by' => $staff->id,
                'asked_at' => $now, 'answer_by' => DhakaTime::dayEnd($now->addDays(self::DAYS))->subSecond(), 'created_at' => $now,
            ]);
            $this->history->step($complaint, $staff->id, in_array($complaint->status, ['open', 'acknowledged'], true) ? ['status' => 'investigating'] : [], null, false);
            $this->news->asks($asked);
        }, 3);
    }
}
