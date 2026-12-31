<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\DataRights;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use App\Modules\Accounts\Support\Sections\SectionPart;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Models\DoctorChatMessage;
use App\Modules\DoctorPortal\Support\HelperChats;
use Illuminate\Support\Facades\DB;

/**
 * `doctors.chats` (plan-WP-19, personal data): what a person and a doctor wrote to each other outside of a call, in the copy of their data.
 * Why a doctor gave a chat back is for the office and is not in it. A deletion keeps the chats: an answer of a doctor is part of the health
 * record, which has its own years. Only the typed reason of the giving back goes at once.
 */
final class ChatSection implements PersonDataSection
{
    public const string KEY = 'doctors.chats';

    /** The line "a visit is offered" of WP-17: a word for the page. */
    private const string VISIT_OFFERED = 'visit_offered';

    private const string RECORD = 'part of the health record, retention.health_records.years_after_last_activity, plan-WP-19 decision 24';

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['doctor_chats', 'doctor_chat_messages'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $chats = DoctorChat::query()->where('person_id', $personId)->orderByDesc('created_at')->orderByDesc('id')->get();
        $messages = DoctorChatMessage::query()->whereIn('chat_id', $chats->pluck('id'))->orderBy('sent_at')->orderBy('id')->get()->groupBy('chat_id');
        foreach ($chats as $chat) {
            $part->line('chat', SectionPart::moment($chat->created_at), SectionPart::word("chat_origin.{$chat->origin}"), SectionPart::word("chat_status.{$chat->status}"));
            foreach ($messages->get($chat->id) ?? [] as $one) {
                /** @var DoctorChatMessage $one */
                $isOffer = $one->sender_side === 'system' && $one->body_enc === self::VISIT_OFFERED;
                $level = HelperChats::levelOf($one);
                $by = $one->sender_side === 'doctor' ? "{$one->doctor_name_snapshot}, BMDC {$one->bmdc_snapshot}" : null;
                $part->line('chat_line', SectionPart::moment($one->sent_at), $by ?? SectionPart::word("chat_side.{$one->sender_side}"),
                    match (true) {
                        $isOffer => SectionPart::word('chat_visit_offered'),
                        $level !== null => SectionPart::word("chat_helper_{$level}"),
                        default => $one->body_enc,
                    }, $one->file_id === null ? null : SectionPart::word('chat_file'));
                $part->resource([
                    'resourceType' => 'Communication', 'id' => $one->id, 'status' => 'completed', 'subject' => ['reference' => "Patient/{$personId}"],
                    'partOf' => [['identifier' => ['value' => $chat->id]]], 'sent' => SectionPart::moment($one->sent_at),
                    'sender' => ['display' => $by ?? $one->sender_side],
                    ...($one->body_enc === null ? [] : ['payload' => [['contentString' => match (true) {
                        $isOffer => 'A visit was offered.',
                        $level !== null => "Sent from the helper: {$level}.",
                        default => $one->body_enc,
                    }]]]),
                ]);
            }
        }
        $bundle->put(self::KEY, $part->toArray());
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        $chats = DB::table('doctor_chats')->where('person_id', $personId);
        $reasons = ErasureLog::anonymise($ctx, 'doctor_chats', 'UPDATE doctor_chats SET release_reason = NULL WHERE person_id = ? AND release_reason IS NOT NULL RETURNING id', [$personId]);

        return (new ErasureReport)
            ->anonymised('doctor_chats', $reasons, ['release_reason'])
            ->kept('doctor_chats', $chats->count(), self::RECORD)
            ->kept('doctor_chat_messages', DB::table('doctor_chat_messages')->whereIn('chat_id', $chats->select('id'))->count(), self::RECORD);
    }
}
