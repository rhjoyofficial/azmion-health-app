<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Notify\MessageState;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Accounts\Support\InvitationTexts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Writes on an invitation when a service took its text (`sms_sent_at`, plan-WP-15): the moment stands in the row of the text. It is
 * told after each invitation, and every five minutes it looks at all of them, because a text may leave at a later try and a
 * worker may die in between. An invitation waits some days at most, so only the last 31 days are looked at.
 */
final class NoteInvitationTextedJob implements ShouldQueue
{
    use Queueable;

    private const int DAYS = 31;

    /** @param  string|null  $invitationId  null: every invitation that waits for it */
    public function __construct(public readonly ?string $invitationId = null)
    {
        $this->onQueue(QueueName::Default);
    }

    public function handle(Clock $clock): void
    {
        $since = $clock->now()->subDays(self::DAYS)->format('Y-m-d H:i:s.uP');
        DB::update("UPDATE account_invitations i SET sms_sent_at = m.sent_at
            FROM message_logs m
            WHERE i.sms_sent_at IS NULL AND i.created_at > ? AND (?::uuid IS NULL OR i.id = ?::uuid)
              AND m.about_type = 'invitation' AND m.about_id = i.id AND m.template_key = ? AND m.created_at > ?
              AND m.status IN (?, ?, ?) AND m.sent_at IS NOT NULL", [
            $since, $this->invitationId, $this->invitationId, InvitationTexts::KEY, $since,
            MessageState::Sent->value, MessageState::Delivered->value, MessageState::Logged->value,
        ]);
    }
}
