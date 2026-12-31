<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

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

    /** The case of this talk that nobody has answered yet. */
    public function waiting(string $talkId): ?string
    {
        return DoctorChat::query()->where('ai_chat_session_id', $talkId)->whereIn('status', ['awaiting_payment', 'waiting', 'assigned'])->value('id');
    }

    /** The newest case of this talk. */
    public function newest(string $talkId): ?string
    {
        return DoctorChat::query()->where('ai_chat_session_id', $talkId)->orderByDesc('created_at')->orderByDesc('id')->value('id');
    }

    /**
     * How many cases came from these talks since then.
     *
     * @param  list<string>  $talkIds
     */
    public function sentSince(array $talkIds, CarbonImmutable $since): int
    {
        return DoctorChat::query()->whereIn('ai_chat_session_id', $talkIds)->where('created_at', '>=', $since)->count();
    }

    /**
     * Inside a transaction that holds the talk; the database refuses a second one that waits.
     *
     * @param  'normal'|'beyond_normal'|'danger'  $level
     * @param  non-empty-list<string>  $words  of the person, oldest first
     */
    public function open(string $personId, string $talkId, string $byUserId, string $level, array $words, CarbonImmutable $now, CarbonImmutable $dueAt): DoctorChat
    {
        $chat = DoctorChat::query()->create(['person_id' => $personId, 'origin' => self::ORIGIN, 'ai_chat_session_id' => $talkId, 'status' => 'waiting',
            'sla_due_at' => $dueAt, 'fee_taka' => 0, 'created_at' => $now, 'updated_at' => $now]);
        DoctorChatMessage::query()->create(['chat_id' => $chat->id, 'sender_side' => 'system', 'body_enc' => self::LEVEL.$level,
            'sent_at' => $now->subMicroseconds(count($words) + 1), 'created_at' => $now]);
        foreach ($words as $index => $text) {
            // A moment apart, so that they stay in their order and before every answer.
            DoctorChatMessage::query()->create(['chat_id' => $chat->id, 'sender_side' => 'patient', 'sender_user_id' => $byUserId, 'body_enc' => $text,
                'sent_at' => $now->subMicroseconds(count($words) - $index), 'created_at' => $now]);
        }

        return $chat;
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
