<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Chats;

use App\Core\Audit\AccessLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\DoctorPortal\Models\DoctorChatMessage;
use App\Modules\DoctorPortal\Support\HelperChats;
use App\Modules\DoctorPortal\Support\OwnSideChats;
use App\Modules\Payments\Support\PayAddress;
use Illuminate\Support\Str;

/** What was sent to a doctor on duty and what the doctor answered, for the side of the person (PA-77). No time is promised. */
final readonly class ReadOwnChat
{
    private const int LINES = 50;

    public function __construct(private OwnSideChats $chats, private AccessLogger $access, private Clock $clock) {}

    /** @return array{0: array<string, mixed>, 1: string, 2: PersonBasis} DoctorAnswer, the person it is about, as whom it was read */
    public function handle(User $reader, string $chatId, ?string $before = null): array
    {
        [$chat, $basis] = $this->chats->find($reader, $chatId);
        if ($basis !== PersonBasis::Own) {
            $this->access->log($chat->person_id, $chat, PersonAccess::accessBasis($basis));
        }
        $lines = $chat->messages()->whereIn('sender_side', ['patient', 'doctor', 'system'])
            ->when($before !== null && Str::isUuid($before), fn ($older) => $older->where('sent_at', '<', DoctorChatMessage::query()->where('chat_id', $chat->id)->whereKey($before)->select('sent_at')))
            ->orderByDesc('sent_at')->orderByDesc('id')->limit(self::LINES + 1)->get();

        return [[
            'id' => $chat->id,
            'state' => $this->state($chat),
            'fee' => $chat->status !== 'awaiting_payment' ? null : ['taka' => $chat->fee_taka, 'payBy' => $chat->pay_by?->toIso8601ZuluString(), 'payUrl' => PayAddress::chat($chat->person_id, $chat->id)],
            'lines' => array_values($lines->take(self::LINES)->reverse()->reject(static fn (DoctorChatMessage $one): bool => $one->sender_side === 'system')
                ->map(static fn (DoctorChatMessage $one): array => [
                    'id' => $one->id, 'isDoctor' => $one->sender_side === 'doctor', 'text' => $one->body_enc,
                    'doctor' => $one->doctor_name_snapshot === null ? null : "{$one->doctor_name_snapshot}, BMDC {$one->bmdc_snapshot}", 'at' => $one->sent_at->toIso8601ZuluString(),
                ])->all()),
            'hasMore' => $lines->count() > self::LINES,
            'isFromHelper' => $chat->origin === HelperChats::ORIGIN,
        ], $chat->person_id, $basis];
    }

    /** @return 'unpaid'|'unpaid_ended'|'waiting'|'late'|'answered'|'closed' */
    private function state(DoctorChat $chat): string
    {
        return match (true) {
            $chat->status === 'awaiting_payment' => 'unpaid',
            $chat->status === 'expired' && $chat->fee_taka > 0 => 'unpaid_ended',
            $chat->answered_at !== null => $chat->status === 'closed' ? 'closed' : 'answered',
            in_array($chat->status, ['closed', 'expired'], true) => 'closed',
            default => $chat->sla_due_at->lessThan($this->clock->now()) ? 'late' : 'waiting',
        };
    }
}
