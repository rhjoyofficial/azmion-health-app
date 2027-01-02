<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Models\DoctorChatMessage;
use Carbon\CarbonImmutable;

/**
 * The cases that come from the helper of the patients (plan-WP-21 decision 15), for its module: the only door to write one. The words are
 * copied, so they stay when the talk is deleted. How urgent it was stands in a line of its own, which nobody can leave out.
 */
final readonly class HelperChats
{
    public const string ORIGIN = 'ai_helper';

    /** The line "sent from the helper, this urgent": a word for the page, never shown as it is. */
    private const string LEVEL = 'helper_';

    private const array LEVELS = ['normal', 'beyond_normal', 'danger'];

    public function __construct(private AuditLogger $audit, private Clock $clock, private ChatState $state) {}

    /** The case of this talk that nobody has answered yet. */
    public function waiting(string $talkId): ?string
    {
        return DoctorChat::query()->where('ai_chat_session_id', $talkId)->whereIn('status', ['awaiting_payment', 'waiting', 'assigned'])->value('id');
    }

    /**
     * The newest case of this talk. One that nobody paid does not count, and a danger does not wait for the money of the one before.
     */
    public function newest(string $talkId, bool $isDanger): ?string
    {
        return DoctorChat::query()->where('ai_chat_session_id', $talkId)->whereNotIn('status', $isDanger ? ['expired', 'awaiting_payment'] : ['expired'])->orderByDesc('created_at')->orderByDesc('id')->value('id');
    }

    /**
     * Where these cases stand, and what is open for them, as the page of the case says it.
     *
     * @param  list<string>  $ids
     * @return array<string, array{state: string, fee: array{taka: int, payBy: string|null, payUrl: string}|null}>
     */
    public function standing(array $ids): array
    {
        $chats = $ids === [] ? [] : DoctorChat::query()->whereKey($ids)->get()->all();

        return array_combine(array_map(static fn (DoctorChat $chat): string => $chat->id, $chats),
            array_map(fn (DoctorChat $chat): array => ['state' => $this->state->of($chat), 'fee' => ChatState::fee($chat)], $chats));
    }

    /**
     * How many cases came from these talks since then, without those that nobody paid.
     *
     * @param  list<string>  $talkIds
     */
    public function sentSince(array $talkIds, CarbonImmutable $since): int
    {
        return DoctorChat::query()->whereIn('ai_chat_session_id', $talkIds)->where('created_at', '>=', $since)->where('status', '<>', 'expired')->count();
    }

    /**
     * Inside a transaction that holds the talk; the database refuses a second one that waits. With a fee it waits for its money first.
     *
     * @param  'normal'|'beyond_normal'|'danger'  $level
     * @param  non-empty-list<string>  $words  of the person, oldest first
     */
    public function open(string $personId, string $talkId, string $byUserId, string $level, array $words, CarbonImmutable $now, CarbonImmutable $dueAt, int $feeTaka = 0, ?CarbonImmutable $payBy = null): DoctorChat
    {
        $chat = DoctorChat::query()->create(['person_id' => $personId, 'origin' => self::ORIGIN, 'ai_chat_session_id' => $talkId, 'status' => $feeTaka > 0 ? 'awaiting_payment' : 'waiting',
            'sla_due_at' => $dueAt, 'fee_taka' => $feeTaka, 'pay_by' => $feeTaka > 0 ? $payBy : null, 'created_at' => $now, 'updated_at' => $now]);
        DoctorChatMessage::query()->create(['chat_id' => $chat->id, 'sender_side' => 'system', 'body_enc' => self::LEVEL.$level,
            'sent_at' => $now->subMicroseconds(count($words) + 1), 'created_at' => $now]);
        foreach ($words as $index => $text) {
            // A moment apart, so that they stay in their order and before every answer.
            DoctorChatMessage::query()->create(['chat_id' => $chat->id, 'sender_side' => 'patient', 'sender_user_id' => $byUserId, 'body_enc' => $text,
                'sent_at' => $now->subMicroseconds(count($words) - $index), 'created_at' => $now]);
        }

        return $chat;
    }

    /**
     * Ends a case that waits for its money, inside a transaction. Read again under its lock: it may have been paid a moment ago.
     *
     * @param  'not_paid'|'danger'  $why
     */
    public function endUnpaid(string $chatId, string $why): bool
    {
        $chat = DoctorChat::query()->whereKey($chatId)->lockForUpdate()->first();
        if ($chat?->status !== 'awaiting_payment') {
            return false;
        }
        $chat->update(['status' => 'expired', 'updated_at' => $this->clock->now()]);
        $this->audit->audit('doctor_chat.ended_unpaid', $chat, before: ['status' => 'awaiting_payment'], after: ['status' => 'expired', 'why' => $why]);

        return true;
    }

    /** The talk goes, its case stays: the words of the person were copied into it. */
    public function forgetTalk(string $talkId): void
    {
        DoctorChat::query()->where('ai_chat_session_id', $talkId)->update(['ai_chat_session_id' => null]);
    }

    /** @return 'normal'|'beyond_normal'|'danger'|null the level this line stands for; null: an ordinary line */
    public static function levelOf(DoctorChatMessage $line): ?string
    {
        if ($line->sender_side !== 'system') {
            return null;
        }

        return array_find(self::LEVELS, static fn (string $level): bool => $line->body_enc === self::LEVEL.$level);
    }
}
