<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Core\Time\Clock;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\Payments\Support\PayAddress;

/** Where a case of the person's side stands, and what is still open for it. The one source for every page that speaks of it. */
final readonly class ChatState
{
    public function __construct(private Clock $clock) {}

    /** @return 'unpaid'|'unpaid_ended'|'waiting'|'late'|'answered'|'closed' */
    public function of(DoctorChat $chat): string
    {
        return match (true) {
            $chat->status === 'awaiting_payment' => 'unpaid',
            $chat->status === 'expired' && $chat->fee_taka > 0 => 'unpaid_ended',
            $chat->answered_at !== null => $chat->status === 'closed' ? 'closed' : 'answered',
            in_array($chat->status, ['closed', 'expired'], true) => 'closed',
            default => $chat->sla_due_at->lessThan($this->clock->now()) ? 'late' : 'waiting',
        };
    }

    /** @return array{taka: int, payBy: string|null, payUrl: string}|null null: nothing is open */
    public static function fee(DoctorChat $chat): ?array
    {
        return $chat->status !== 'awaiting_payment' ? null
            : ['taka' => $chat->fee_taka, 'payBy' => $chat->pay_by?->toIso8601ZuluString(), 'payUrl' => PayAddress::chat($chat->person_id, $chat->id)];
    }
}
