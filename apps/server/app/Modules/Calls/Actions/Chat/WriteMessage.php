<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Chat;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Calls\Events\ConsultMessageCreated;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Calls\Support\BesideTheCall;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Calls\Support\NextMoment;
use Illuminate\Support\Facades\DB;

/**
 * One line beside a call (plan-WP-16 decision 19): stored sealed, then announced with its id alone. It is health data: neither the audit
 * log nor the live line holds a word of it.
 *
 * Under the lock of the consult: a consult that is closed in the same moment takes no line any more, and of two lines the later one also
 * has the later time. A page asks for "what came after this line", so a line that arrived behind it must not stand before it.
 */
final class WriteMessage
{
    public function __construct(
        private readonly MayEnter $mayEnter,
        private readonly BesideTheCall $beside,
        private readonly ConsultRows $rows,
        private readonly NextMoment $moments,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws CallProblem */
    public function handle(User $user, string $consultId, string $body): CallMessage
    {
        return DB::transaction(function () use ($user, $consultId, $body): CallMessage {
            $consult = $this->rows->lock($consultId);
            $this->beside->assertOpen($consult, $this->mayEnter->assert($user, $consult));
            $message = CallMessage::query()->create([
                'consult_id' => $consult->id, 'sender_user_id' => $user->id, 'body_enc' => $body, 'sent_at' => $this->moments->of($consult->id),
            ]);
            $this->audit->audit('call.message_sent', $message);
            DB::afterCommit(static fn () => ConsultMessageCreated::dispatch($message->consult_id, $message->id));

            return $message;
        }, 3);
    }
}
