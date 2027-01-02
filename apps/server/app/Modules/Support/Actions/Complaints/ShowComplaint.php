<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Complaints;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditLogger;
use App\Core\Phone\BdPhone;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Support\VisitsToName;
use App\Modules\Payments\Contracts\RefundRequestDoor;
use App\Modules\Support\Actions\Alarm\SeeAlarm;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ComplaintEvent;
use App\Modules\Support\Models\ComplaintStatement;
use App\Modules\Support\Support\ComplaintReaders;
use App\Modules\Support\Support\LoginNames;
use App\Modules\Support\Support\StaffWho;
use Illuminate\Support\Facades\DB;

/** One complaint for whoever of ours may read it (AD-19, plan-WP-15 decisions 27 to 30). Each opening is one line in the access log of the person. */
final class ShowComplaint
{
    private const int MONTHS = 12;

    public function __construct(
        private readonly DeskCase $cases,
        private readonly ComplaintReaders $readers,
        private readonly VisitsToName $visits,
        private readonly ReplyToComplaint $reply,
        private readonly RefundRequestDoor $refunds,
        private readonly AccessLogger $access,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @return array<string, mixed> ComplaintCase of types/complaint-pages.d.ts */
    public function handle(User $staff, string $id): array
    {
        $case = $this->cases->find($staff, $id);
        $lines = ComplaintLines::of($case)->with('byUser')->get()->all();
        $questions = $case->statements()->orderBy('asked_at')->orderBy('id')->get()->all();
        $names = LoginNames::of([
            $case->raised_by, $case->assigned_to, $case->about_user_id, $case->urgent_seen_by, ...array_column($lines, 'by_user_id'), ...array_column($questions, 'asked_by'),
        ]);
        $isAdmin = $this->readers->holds($staff, 'ADM');
        $isLead = $isAdmin || $this->readers->holds($staff, 'ML');
        $isInWork = in_array($case->status, ListComplaints::IN_WORK, true);
        $isMine = $isInWork && $case->assigned_to === $staff->id && ($isAdmin || $case->reopened_count < ReopenComplaint::ADMIN_FROM);
        if ($case->person_id !== null) {
            DB::transaction(fn () => $this->access->log((string) $case->person_id, $case, AccessBasis::StaffPermission));
        }
        [$name, $phone, $mail] = $this->writer($case, $names);

        return [
            'id' => $case->id, 'number' => $case->number, 'topic' => $case->category, 'state' => $case->status, 'isClinical' => $case->clinical,
            'words' => $case->description_enc, 'answer' => $case->resolution_enc,
            'name' => $name, 'who' => $case->contact_message_id !== null ? 'contact_page' : $case->raisedBy?->account_kind,
            'phone' => $phone === null ? null : BdPhone::mask($phone), 'email' => $mail,
            'createdAt' => $case->created_at->toIso8601ZuluString(), 'dueAt' => $case->due_at->toIso8601ZuluString(),
            'isLate' => $isInWork && $case->due_at->lt($this->clock->now()),
            'resolvedAt' => $case->resolved_at?->toIso8601ZuluString(), 'reopened' => $case->reopened_count,
            'urgentAt' => SeeAlarm::stateOf($case), 'seenBy' => $names[$case->urgent_seen_by] ?? null,
            'handledBy' => $names[$case->assigned_to] ?? null, 'isMine' => $isMine,
            'doctor' => $case->about_doctor_id === null ? null : [
                'name' => (string) DB::table('doctors')->where('id', $case->about_doctor_id)->value('full_name'),
                // The count is for admins alone; the rest of us judge one case at a time.
                'complaints' => $isAdmin ? Complaint::query()->where('about_doctor_id', $case->about_doctor_id)->where('created_at', '>=', $this->clock->now()->subMonths(self::MONTHS))->count() : null,
                'peopleThatDay' => $case->booking_id === null ? null : $this->visits->onThatDay($case->booking_id),
                'isHeard' => $this->reply->isDoctorHeard($case),
            ],
            'colleague' => $case->about_user_id === null ? null : ['id' => $case->about_user_id, 'name' => $names[$case->about_user_id] ?? null],
            'visitAt' => $this->visits->one($case->booking_id)['at'] ?? null, 'hasVisit' => $case->booking_id !== null || $case->consult_id !== null,
            'refundUrl' => $case->booking_id === null ? null : $this->refunds->of($staff, $case->booking_id),
            'lines' => array_map(fn (ComplaintEvent $line): array => [
                'id' => $line->id, 'at' => $line->at->toIso8601ZuluString(), 'by' => $names[$line->by_user_id] ?? null, 'isFromPerson' => ComplaintLines::isFromPerson($case, $line),
                'isForPerson' => $line->visible_to_patient, 'state' => $line->from_status === $line->to_status ? null : $line->to_status,
                'changed' => $line->changed, 'note' => $line->note_enc,
            ], $lines),
            'questions' => array_map(fn (ComplaintStatement $one): array => [
                'id' => $one->id, 'question' => $one->question_enc, 'namesVisit' => $one->names_visit, 'askedBy' => $names[$one->asked_by] ?? null,
                'askedAt' => $one->asked_at->toIso8601ZuluString(), 'answerBy' => $one->answer_by->toIso8601ZuluString(),
                'answer' => $one->answer_enc, 'answeredAt' => $one->answered_at?->toIso8601ZuluString(),
            ], $questions),
            'colleagues' => $isMine ? $this->colleagues($staff) : [],
            'may' => [
                'take' => $isInWork && $case->assigned_to !== $staff->id && ($isAdmin || ($case->assigned_to === null && $case->reopened_count < ReopenComplaint::ADMIN_FROM)),
                'unmark' => $isMine && $isLead,
                'nameVisit' => $isMine && $isLead && $case->booking_id !== null,
                'addVisit' => $isLead && $case->booking_id === null && $case->consult_id === null,
                'ask' => $isMine && $case->about_doctor_id !== null,
            ],
        ];
    }

    /** The whole number of whoever complained, to call them; written down with the name of the one who asked. */
    public function number(User $staff, string $id): ?string
    {
        return DB::transaction(function () use ($staff, $id): ?string {
            $case = $this->cases->find($staff, $id);
            $phone = $this->writer($case, [])[1];
            if ($phone !== null) {
                $this->audit->audit('support.number_shown', $case);
            }

            return $phone;
        });
    }

    /**
     * Whom we answer: the login that filed it, or whoever wrote on the contact page.
     *
     * @param  array<string, string>  $names
     * @return array{0: string|null, 1: string|null, 2: string|null} name, whole number, mail address
     */
    private function writer(Complaint $case, array $names): array
    {
        $message = $case->contact_message_id === null ? null : $case->contactMessage()->first();
        if ($message !== null) {
            return [$message->name_enc, $message->phone_enc, $message->email_enc];
        }
        $phone = $case->raisedBy()->first()?->phone_enc;

        return [$names[$case->raised_by] ?? null, is_string($phone) && $phone !== '' ? $phone : null, null];
    }

    /** @return list<array{id: string, name: string}> whom of our people a complaint can be about */
    private function colleagues(User $staff): array
    {
        $names = LoginNames::of(array_column(array_filter(StaffWho::all(), fn (User $one): bool => $one->id !== $staff->id), 'id'));
        asort($names);

        return array_map(fn (string $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($names), array_values($names));
    }
}
