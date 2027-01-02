<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Chats;

use App\Core\Audit\AccessLogger;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\DoctorPortal\Models\DoctorChatMessage;
use App\Modules\DoctorPortal\Support\ChatState;
use App\Modules\DoctorPortal\Support\HelperChats;
use App\Modules\DoctorPortal\Support\OwnSideChats;
use App\Modules\Payments\Support\PaidChatMoney;
use Illuminate\Support\Str;

/** What was sent to a doctor on duty and what the doctor answered, for the side of the person (PA-77). No time is promised. */
final readonly class ReadOwnChat
{
    private const int LINES = 50;

    public function __construct(private OwnSideChats $chats, private AccessLogger $access, private ChatState $state, private PaidChatMoney $money) {}

    /** @return array{0: array<string, mixed>, 1: string, 2: PersonBasis} DoctorAnswer, the person it is about, as whom it was read */
    public function handle(User $reader, string $chatId, ?string $before = null): array
    {
        [$chat, $basis] = $this->chats->find($reader, $chatId);
        if ($basis !== PersonBasis::Own) {
            $this->access->log($chat->person_id, $chat, PersonAccess::accessBasis($basis));
        }
        $state = $this->state->of($chat);
        $lines = $chat->messages()->whereIn('sender_side', ['patient', 'doctor', 'system'])
            ->when($before !== null && Str::isUuid($before), fn ($older) => $older->where('sent_at', '<', DoctorChatMessage::query()->where('chat_id', $chat->id)->whereKey($before)->select('sent_at')))
            ->orderByDesc('sent_at')->orderByDesc('id')->limit(self::LINES + 1)->get();

        return [[
            'id' => $chat->id,
            'state' => $state,
            'fee' => ChatState::fee($chat),
            'paid' => $state === 'late' && $chat->checkout_id !== null ? $this->money->of($reader, $chat->checkout_id) : null,
            'lines' => array_values($lines->take(self::LINES)->reverse()->reject(static fn (DoctorChatMessage $one): bool => $one->sender_side === 'system')
                ->map(static fn (DoctorChatMessage $one): array => [
                    'id' => $one->id, 'isDoctor' => $one->sender_side === 'doctor', 'text' => $one->body_enc,
                    'doctor' => $one->doctor_name_snapshot === null ? null : "{$one->doctor_name_snapshot}, BMDC {$one->bmdc_snapshot}", 'at' => $one->sent_at->toIso8601ZuluString(),
                ])->all()),
            'hasMore' => $lines->count() > self::LINES,
            'isFromHelper' => $chat->origin === HelperChats::ORIGIN,
        ], $chat->person_id, $basis];
    }
}
