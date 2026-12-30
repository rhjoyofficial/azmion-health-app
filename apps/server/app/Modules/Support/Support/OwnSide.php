<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Support\PersonsNear;
use App\Modules\Support\Actions\Alarm\SeeAlarm;
use App\Modules\Support\Enums\TaskKind;
use App\Modules\Support\Models\SupportTask;
use App\Modules\Support\Models\SupportThread;
use Illuminate\Support\Facades\DB;

/**
 * Nobody of the office reads or answers a conversation of their own side: a conversation can say "I am pregnant" exactly like a
 * prescription. Their own side is whoever has the same phone number as they (one human, two logins), and every person that the family
 * module knows near them: their family, grown up or not, whom they care for, who shares records with them. PersonsNear names too many
 * rather than too few, also somebody who has left the family, and that is right here: a colleague does it, and nobody waits longer.
 *
 * Two exceptions. Because a life goes before privacy: a danger word nobody has seen yet may be opened by anybody on duty, with the
 * number to call. Its opening has a word of its own in the audit log, next to the line in the access log. And a wish for a call is not
 * left alone: when everybody who works today and holds the right to call is near that person, the own side may do it, each step with a
 * line of its own. The conversation stays closed to them also then.
 */
final readonly class OwnSide
{
    public const string REFUSED = 'support.own_side_refused';

    public const string DANGER_OPENED = 'support.own_side_danger_opened';

    public const string CALLED_ALONE = 'support.own_side_called_alone';

    public function __construct(private PersonsNear $near, private AuditLogger $audit) {}

    /**
     * @param  array<int, string|null>  $logins
     * @return array<string, true> those of the logins that are the own side of this one, by login: two statements for a whole list
     */
    public function among(User $staff, array $logins): array
    {
        $asked = array_values(array_unique(array_filter($logins)));
        if ($asked === []) {
            return [];
        }
        $own = DB::select(<<<'SQL'
            SELECT asked.id FROM users asked WHERE asked.id = ANY (?::uuid[]) AND (
                users_same_person(asked.id, ?::uuid)
                OR EXISTS (SELECT 1 FROM users same JOIN persons p ON p.user_id = same.id
                    WHERE (same.id = asked.id OR same.phone_hash = asked.phone_hash) AND p.id = ANY (?::uuid[]))
            )
            SQL, [self::array($asked), $staff->id, self::array($this->near->of($staff))]);

        return array_fill_keys(array_column($own, 'id'), true);
    }

    public function isOwn(User $staff, string $login): bool
    {
        return $this->among($staff, [$login]) !== [];
    }

    /** Only the task of a call-back leads to a conversation. Every other one says "please call" and nothing about why. */
    public static function loginOf(SupportTask $task): ?string
    {
        return $task->kind === TaskKind::CallBack->value && $task->source_type === 'support_thread' ? $task->user_id : null;
    }

    /**
     * Of these logins, which are the own side of this one: those that everybody else who works today and may call is near as well. The
     * first colleague who is near nobody of them ends the search, so it is short except where the whole office is one family.
     *
     * @param  list<string>  $ownLogins
     * @return array<string, true> by login
     */
    public function withNobodyElse(User $staff, array $ownLogins): array
    {
        $left = array_fill_keys($ownLogins, true);
        foreach ($left === [] ? [] : StaffWho::othersWith(SupportPermissions::TASKS_WORK, $staff) as $other) {
            $left = $this->among($other, array_keys($left));
            if ($left === []) {
                break;
            }
        }

        return $left;
    }

    /**
     * Before the transaction of the Action, so that the refusal does not take its own line away.
     *
     * @return bool it is their own side, and nobody from outside it is there who may call: the Action writes calledAlone()
     *
     * @throws SupportProblem colleague_does
     */
    public function isCalledAlone(User $staff, string $taskId): bool
    {
        $task = SupportTask::query()->findOrFail($taskId);
        $login = self::loginOf($task);
        if ($login === null || ! $this->isOwn($staff, $login)) {
            return false;
        }
        if ($this->withNobodyElse($staff, [$login]) === []) {
            $this->refuse($task);
        }

        return true;
    }

    /** In the transaction of the step. */
    public function calledAlone(SupportTask $task): void
    {
        $this->audit->audit(self::CALLED_ALONE, $task);
    }

    /**
     * The same for a conversation.
     *
     * @throws SupportProblem colleague_does
     */
    public function refuseThread(User $staff, string $threadId): void
    {
        $thread = SupportThread::query()->findOrFail($threadId);
        if ($this->isOwn($staff, $thread->user_id)) {
            $this->refuse($thread);
        }
    }

    /**
     * To read it, or to have the number: refused as well, unless a danger word waits that nobody has seen.
     *
     * @return bool it is their own side, and opened for the danger word alone
     *
     * @throws SupportProblem colleague_does
     */
    public function isOpenedForDanger(User $staff, SupportThread $thread): bool
    {
        if (! $this->isOwn($staff, $thread->user_id)) {
            return false;
        }
        if (SeeAlarm::stateOf($thread) === null) {
            $this->refuse($thread);
        }

        return true;
    }

    /** Without a word of what it is about. */
    private function refuse(SupportThread|SupportTask $case): never
    {
        $this->audit->audit(self::REFUSED, $case);

        throw new SupportProblem('colleague_does');
    }

    /** @param  array<array-key, string>  $ids */
    private static function array(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}
