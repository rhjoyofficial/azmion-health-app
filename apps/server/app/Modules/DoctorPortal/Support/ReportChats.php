<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Models\DoctorChatMessage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The rows of a report after a consult (plan-WP-17 decision 39): one chat for each consult, free, with the doctor of the consult. It asks
 * nobody's right and decides nothing: SendReport and AnswerReport in the Prescriptions module do. What was written is never changed.
 */
final readonly class ReportChats
{
    public const string ORIGIN = 'report_followup';

    /** The line "a visit is offered": a word for the page, never shown as it is. */
    public const string VISIT_OFFERED = 'visit_offered';

    public function find(string $chatId): ?ReportChat
    {
        $chat = Str::isUuid($chatId) ? $this->all()->whereKey(strtolower($chatId))->first() : null;

        return $chat === null ? null : ReportChat::of($chat);
    }

    public function ofConsult(string $consultId): ?ReportChat
    {
        $chat = $this->all()->where('consult_id', $consultId)->first();

        return $chat === null ? null : ReportChat::of($chat);
    }

    /** Holds the chat until the transaction ends: a paper that is added and an answer never pass each other. */
    public function lock(string $chatId): ReportChat
    {
        DB::update('UPDATE doctor_chats SET updated_at = updated_at WHERE id = ?', [$chatId]);

        return ReportChat::of($this->all()->whereKey($chatId)->firstOrFail());
    }

    /** A free chat is born waiting and given to its doctor at once; the database refuses a second one for the consult. */
    public function open(string $personId, string $consultId, string $doctorId, CarbonImmutable $now, CarbonImmutable $dueAt): ReportChat
    {
        $chat = DoctorChat::query()->create(['person_id' => $personId, 'origin' => self::ORIGIN, 'consult_id' => $consultId, 'status' => 'waiting',
            'sla_due_at' => $dueAt, 'fee_taka' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $chat->update(['status' => 'assigned', 'assigned_doctor_id' => $doctorId, 'assigned_at' => $now, 'updated_at' => $now]);

        return ReportChat::of($chat->refresh());
    }

    /**
     * What the patient's side sends: the note first, then a line for every paper.
     *
     * @param  list<string>  $fileIds
     */
    public function add(ReportChat $chat, string $byUserId, ?string $note, array $fileIds, CarbonImmutable $now): void
    {
        foreach ([...($note === null ? [] : [['body_enc' => $note]]), ...array_map(static fn (string $id): array => ['file_id' => $id], $fileIds)] as $what) {
            DoctorChatMessage::query()->create(['chat_id' => $chat->id, 'sender_side' => 'patient', 'sender_user_id' => $byUserId, 'sent_at' => $now, 'created_at' => $now, ...$what]);
        }
    }

    public function answer(ReportChat $chat, string $byUserId, string $name, string $number, ?string $text, bool $offersVisit, CarbonImmutable $now): void
    {
        if ($text !== null) {
            DoctorChatMessage::query()->create(['chat_id' => $chat->id, 'sender_side' => 'doctor', 'sender_user_id' => $byUserId, 'doctor_name_snapshot' => $name,
                'bmdc_snapshot' => $number, 'body_enc' => $text, 'sent_at' => $now, 'created_at' => $now]);
        }
        if ($offersVisit) {
            DoctorChatMessage::query()->create(['chat_id' => $chat->id, 'sender_side' => 'system', 'body_enc' => self::VISIT_OFFERED, 'sent_at' => $now, 'created_at' => $now]);
        }
        DoctorChat::query()->whereKey($chat->id)->update(['status' => 'answered', 'answered_at' => $now, 'updated_at' => $now]);
    }

    /** @return list<ReportLine> the oldest first */
    public function lines(string $chatId): array
    {
        return array_values(DoctorChatMessage::query()->where('chat_id', $chatId)->orderBy('sent_at')->orderBy('id')->get()
            ->map(static fn (DoctorChatMessage $one): ReportLine => new ReportLine($one->sender_side, $one->body_enc, $one->file_id, $one->doctor_name_snapshot, $one->bmdc_snapshot, $one->sent_at))->all());
    }

    /** @return list<string> the files that were sent already */
    public function files(string $chatId): array
    {
        return array_values(DoctorChatMessage::query()->where('chat_id', $chatId)->whereNotNull('file_id')->pluck('file_id')->map(strval(...))->all());
    }

    /** @return Paginated<ReportChat> what waits for the answer of this doctor, the soonest end first */
    public function waitingFor(string $doctorId, ListQuery $query): Paginated
    {
        return $query->defaultSort('sla_due_at')->cursor($this->all()->where('assigned_doctor_id', $doctorId)->where('status', 'assigned'))->through(ReportChat::of(...));
    }

    /** @return Paginated<ReportChat> without an answer when the hours are over: the list of the office */
    public function late(CarbonImmutable $now, ListQuery $query): Paginated
    {
        return $query->defaultSort('sla_due_at')->cursor($this->all()->where('status', 'assigned')->where('sla_due_at', '<=', $now->format('Y-m-d H:i:s.uP')))->through(ReportChat::of(...));
    }

    /** @return Builder<DoctorChat> */
    private function all(): Builder
    {
        return DoctorChat::query()->where('origin', self::ORIGIN);
    }
}
