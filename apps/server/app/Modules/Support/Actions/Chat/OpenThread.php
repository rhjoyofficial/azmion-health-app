<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Chat;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Support\Models\SupportMessage;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Support\Support\Urgent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The one open conversation of a login, locked, and a line in it (plan-WP-15 decision 21). Two first messages at the same moment are one
 * conversation with both lines (race N10): the partial unique index lets one row in, and the other writer waits for it here.
 *
 * It names the own person of the login, never somebody else: a chat stays with whoever wrote it.
 */
final class OpenThread
{
    public function __construct(private readonly Clock $clock, private readonly Urgent $urgent) {}

    /**
     * Inside the transaction of the caller.
     *
     * @param  'chat'|'call_back'  $kind
     * @return array{SupportThread, bool} locked; true: it is new
     */
    public function lock(User $writer, string $kind, ?CarbonImmutable $callAt = null): array
    {
        $now = $this->clock->now();
        $row = new SupportThread([
            'user_id' => $writer->id, 'person_id' => DB::table('persons')->where('user_id', $writer->id)->value('id'), 'kind' => $kind, 'status' => 'open',
            'preferred_call_at' => $callAt, 'last_message_at' => $now, 'last_side' => 'user', 'created_at' => $now, 'updated_at' => $now,
        ]);
        // Closed between the two statements by somebody else: the next try makes a new one.
        for ($try = 0; $try < 3; $try++) {
            $isNew = SupportThread::query()->insertOrIgnore($row->getAttributes()) === 1;
            $thread = SupportThread::query()->where('user_id', $writer->id)->where('kind', $kind)->where('status', '<>', 'closed')->lockForUpdate()->first();
            if ($thread !== null) {
                return [$thread, $isNew];
            }
        }

        throw new RuntimeException('no open conversation after three tries');
    }

    /** @return SupportMessage the line of the person; a danger word in it puts the conversation on top and rings after the commit */
    public function write(SupportThread $thread, User $writer, string $body): SupportMessage
    {
        $now = $this->clock->now();
        $message = $thread->messages()->create(['sender_user_id' => $writer->id, 'sender_side' => 'user', 'body_enc' => $body, 'sent_at' => $now, 'created_at' => $now]);
        $alarm = $this->urgent->columns($body, $now);
        $thread->update(['status' => 'open', 'last_message_at' => $now, 'last_side' => 'user', ...$alarm]);
        if ($alarm !== []) {
            Urgent::ring();
        }

        return $message;
    }
}
