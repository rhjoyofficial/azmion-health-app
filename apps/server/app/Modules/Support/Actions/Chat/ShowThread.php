<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Chat;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditLogger;
use App\Core\Phone\BdPhone;
use App\Models\User;
use App\Modules\Support\Actions\Alarm\SeeAlarm;
use App\Modules\Support\Models\SupportTask;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Support\Support\LoginNames;
use App\Modules\Support\Support\OwnSide;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Support\Facades\DB;

/**
 * One conversation for the office (plan-WP-15 decision 21): the name, the lines, the masked number. No way from here into the health
 * records. Every opening is one line in the access log of the person; the whole number is shown on demand and that is written down too.
 */
final class ShowThread
{
    public function __construct(private readonly ThreadLines $lines, private readonly AccessLogger $access, private readonly AuditLogger $audit, private readonly OwnSide $sides) {}

    /**
     * @return array<string, mixed> SupportThreadPage without its addresses
     *
     * @throws SupportProblem colleague_does
     */
    public function handle(User $staff, string $threadId, ?string $before): array
    {
        $thread = SupportThread::query()->findOrFail($threadId);
        $isOwnSide = $this->sides->isOpenedForDanger($staff, $thread);
        $writer = $thread->user()->firstOrFail();
        $names = LoginNames::of([$thread->user_id, $thread->assigned_to, $thread->urgent_seen_by, ...$thread->messages()->where('sender_side', 'staff')->distinct()->pluck('sender_user_id')->all()]);
        $task = $thread->kind === 'call_back'
            ? SupportTask::query()->where('kind', 'call_back')->where('source_type', 'support_thread')->where('source_id', $thread->id)->first(['id', 'status', 'tries']) : null;

        return DB::transaction(function () use ($thread, $writer, $names, $task, $before, $isOwnSide): array {
            if ($isOwnSide) {
                $this->audit->audit(OwnSide::DANGER_OPENED, $thread);
            }
            if ($thread->person_id !== null) {
                $this->access->log($thread->person_id, $thread, AccessBasis::StaffPermission);
            }

            $lines = $this->lines->of($thread, $before, $names);

            return [
                'id' => $thread->id,
                'kind' => $thread->kind,
                'name' => $names[$thread->user_id] ?? null,
                'who' => $writer->account_kind,
                'phone' => self::phoneOf($writer) === null ? null : BdPhone::mask((string) self::phoneOf($writer)),
                'state' => match ($thread->status) {
                    'open' => 'waiting', 'waiting_user' => 'answered', default => 'closed'
                },
                'isOwnSide' => $isOwnSide,
                'isUrgent' => SeeAlarm::stateOf($thread) !== null,
                ...$this->danger($thread, array_column($lines['lines'], 'id')),
                'seenBy' => $names[$thread->urgent_seen_by] ?? null,
                'handledBy' => $names[$thread->assigned_to] ?? null,
                'callAt' => $thread->preferred_call_at?->toIso8601ZuluString(),
                'taskState' => $task?->status,
                'createdAt' => $thread->created_at->toIso8601ZuluString(),
                ...$lines,
            ];
        });
    }

    /**
     * Where the newest unseen danger word stands. Only a page that shows it may say "seen"; every other one leads there.
     *
     * @param  list<string>  $shown  the lines of this page
     * @return array{urgentAt: string|null, urgentBefore: string|null} urgentBefore null: it is the newest line
     */
    private function danger(SupportThread $thread, array $shown): array
    {
        $state = SeeAlarm::stateOf($thread);
        if ($state === null) {
            return ['urgentAt' => null, 'urgentBefore' => null];
        }
        $at = $thread->urgent_at?->format('Y-m-d H:i:s.uP');
        $line = $thread->messages()->where('sender_side', 'user')->where('sent_at', $at)->orderByDesc('id')->value('id');
        if ($line === null || in_array($line, $shown, true)) {
            return ['urgentAt' => $state, 'urgentBefore' => null];
        }

        return ['urgentAt' => null, 'urgentBefore' => $thread->messages()->where('sent_at', '>', $at)->orderBy('sent_at')->orderBy('id')->value('id')];
    }

    /**
     * The whole number of whoever wrote, to call them; written down with the name of the one who asked.
     *
     * @throws SupportProblem colleague_does
     */
    public function number(User $staff, string $threadId): ?string
    {
        $thread = SupportThread::query()->findOrFail($threadId);
        $this->sides->isOpenedForDanger($staff, $thread);

        return DB::transaction(function () use ($thread): ?string {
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
