<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Complaints;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Support\VisitsToName;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ComplaintStatement;
use App\Modules\Support\Support\ComplaintNews;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Our questions to a doctor, and the one answer (plan-WP-15 decision 29). The doctor sees the question, the date and a field; nothing says
 * that there is a complaint, who wrote it or which number it has.
 */
final class OwnQuestions
{
    public function __construct(private readonly VisitsToName $visits, private readonly ComplaintNews $news, private readonly Clock $clock) {}

    /** @return Paginated<array<string, mixed>> */
    public function list(User $doctor, Request $request): Paginated
    {
        return ListQuery::from($request)->defaultSort('-asked_at')->cursor(self::own($doctor))->through(fn (ComplaintStatement $one): array => $this->row($one));
    }

    /** @return array<string, mixed> */
    public function show(User $doctor, string $id): array
    {
        $one = self::own($doctor)->findOrFail($id);
        $visit = $one->names_visit ? $this->visits->one(Complaint::query()->whereKey($one->complaint_id)->value('booking_id')) : null;

        return [...$this->row($one), 'question' => $one->question_enc, 'answer' => $one->answer_enc, 'visitAt' => $visit['at'] ?? null];
    }

    /** One answer, and it stays as it is. @throws SupportProblem */
    public function answer(User $doctor, string $id, string $answer): void
    {
        DB::transaction(function () use ($doctor, $id, $answer): void {
            $caseId = self::own($doctor)->whereKey($id)->firstOrFail(['complaint_id'])->complaint_id;
            // Case before question, the order of our own people (AskDoctor).
            $complaint = Complaint::query()->whereKey($caseId)->lockForUpdate()->firstOrFail();
            $question = self::own($doctor)->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($question->answered_at !== null) {
                throw new SupportProblem('question_answered', 409, 'answer');
            }
            if (in_array($complaint->status, ['resolved', 'closed'], true)) {
                throw new SupportProblem('question_over', 409, 'answer');
            }
            $question->update(['answer_enc' => $answer, 'answered_at' => $this->clock->now()]);
            $this->news->toHandler($complaint, ComplaintNews::NEWS);
        }, 3);
    }

    /** @return Builder<ComplaintStatement> */
    private static function own(User $doctor): Builder
    {
        return ComplaintStatement::query()->whereIn('doctor_id', DoctorRows::ownIds($doctor));
    }

    /** @return array<string, mixed> */
    private function row(ComplaintStatement $one): array
    {
        return [
            'id' => $one->id, 'askedAt' => $one->asked_at->toIso8601ZuluString(), 'answerBy' => $one->answer_by->toIso8601ZuluString(),
            'answeredAt' => $one->answered_at?->toIso8601ZuluString(), 'isLate' => $one->answered_at === null && $one->answer_by->lte($this->clock->now()),
        ];
    }
}
