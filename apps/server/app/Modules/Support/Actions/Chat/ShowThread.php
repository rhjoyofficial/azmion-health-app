<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Chat;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditLogger;
use App\Core\Phone\BdPhone;
use App\Models\User;
use App\Modules\Support\Models\SupportTask;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Support\Support\LoginNames;
use Illuminate\Support\Facades\DB;

/**
 * One conversation for the office (plan-WP-15 decision 21): the name, the lines, the masked number. No way from here into the health
 * records. Every opening is one line in the access log of the person; the whole number is shown on demand and that is written down too.
 */
final class ShowThread
{
    public function __construct(private readonly ThreadLines $lines, private readonly AccessLogger $access, private readonly AuditLogger $audit) {}

    /** @return array<string, mixed> SupportThreadPage without its addresses */
    public function handle(string $threadId, ?string $before): array
    {
        $thread = SupportThread::query()->findOrFail($threadId);
        $writer = $thread->user()->firstOrFail();
        $names = LoginNames::of([$thread->user_id, $thread->assigned_to, $thread->urgent_seen_by, ...$thread->messages()->where('sender_side', 'staff')->distinct()->pluck('sender_user_id')->all()]);
        $task = $thread->kind === 'call_back'
            ? SupportTask::query()->where('kind', 'call_back')->where('source_type', 'support_thread')->where('source_id', $thread->id)->first(['id', 'status', 'tries']) : null;

        return DB::transaction(function () use ($thread, $writer, $names, $task, $before): array {
            if ($thread->person_id !== null) {
                $this->access->log($thread->person_id, $thread, AccessBasis::StaffPermission);
            }

            return [
                'id' => $thread->id,
                'kind' => $thread->kind,
                'name' => $names[$thread->user_id] ?? null,
                'who' => $writer->account_kind,
                'phone' => self::phoneOf($writer) === null ? null : BdPhone::mask((string) self::phoneOf($writer)),
                'state' => match ($thread->status) {
                    'open' => 'waiting', 'waiting_user' => 'answered', default => 'closed'
                },
                'isUrgent' => $thread->urgent_at !== null && $thread->urgent_seen_at === null,
                'seenBy' => $names[$thread->urgent_seen_by] ?? null,
                'handledBy' => $names[$thread->assigned_to] ?? null,
                'callAt' => $thread->preferred_call_at?->toIso8601ZuluString(),
                'taskState' => $task?->status,
                'createdAt' => $thread->created_at->toIso8601ZuluString(),
                ...$this->lines->of($thread, $before, $names),
            ];
        });
    }

    /** The whole number of whoever wrote, to call them; written down with the name of the one who asked. */
    public function number(string $threadId): ?string
    {
        return DB::transaction(function () use ($threadId): ?string {
            $thread = SupportThread::query()->findOrFail($threadId);
            $phone = self::phoneOf($thread->user()->firstOrFail());
            if ($phone !== null) {
                $this->audit->audit('support.number_shown', $thread);
            }

            return $phone;
        });
    }

    private static function phoneOf(User $user): ?string
    {
        return is_string($user->phone_enc) && $user->phone_enc !== '' ? $user->phone_enc : null;
    }
}
