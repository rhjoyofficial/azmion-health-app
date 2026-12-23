<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Http\StaleWrite;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Support\SecondStepLock;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The locks of whoever switches a person off or on again (plan-WP-08 decision 33, "Lock order"): the families the person is
 * in or was a dependant of, in id order; the person; then every login of the work together, in id order. What comes after
 * them (links, tickets, sessions, the request) is the work's own. So an accept, an undo and a keep of one person, and an
 * accept of two adults of one family, never interleave with each other, with a family Action or with a sign-in.
 *
 * The families are read before the locks and again under them. If somebody joined or left in between, nothing was written
 * yet: it starts again, once.
 */
final class DeletionLocks
{
    public function __construct(
        private readonly Families $families,
        private readonly PersonAccess $access,
        private readonly SecondStepLock $lock,
    ) {}

    /**
     * Runs $work in its own transaction, under the locks, with everything that was read before forgotten.
     *
     * @template T
     *
     * @param  Closure(Person): T  $work
     * @param  list<string>  $logins  further logins the work reads or writes; the person's own is always taken
     * @return T
     */
    public function run(string $personId, Closure $work, array $logins = []): mixed
    {
        for ($try = 1; $try <= 2; $try++) {
            [$held, $answer] = DB::transaction(function () use ($personId, $work, $logins): array {
                $person = $this->take($personId, $logins);

                return $person === null ? [false, null] : [true, $work($person)];
            }, 2);
            if ($held) {
                return $answer;
            }
        }

        throw new StaleWrite;
    }

    /**
     * Null: the families changed while the locks were waited for.
     *
     * @param  list<string>  $logins
     */
    private function take(string $personId, array $logins): ?Person
    {
        $groups = self::groupsOf($personId);
        foreach ($groups as $groupId) {
            $this->families->lock($groupId);
        }
        // An UPDATE and not a plain lock: whoever waits for it at REPEATABLE READ gets an error and starts again.
        if (! Str::isUuid($personId) || DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$personId]) === 0) {
            throw new NotFoundHttpException;
        }
        if (self::groupsOf($personId) !== $groups) {
            return null;
        }
        $person = Person::query()->findOrFail($personId);
        $users = array_values(array_unique(array_filter([$person->user_id, ...$logins])));
        sort($users);
        foreach ($users as $userId) {
            $this->lock->lockUser($userId);
        }
        $this->access->forget();

        return $person;
    }

    /** @return list<string> */
    private static function groupsOf(string $personId): array
    {
        if (! Str::isUuid($personId)) {
            return [];
        }

        return array_values(FamilyMember::query()->where('person_id', $personId)
            ->where(fn (Builder $row) => $row->whereNull('left_at')->orWhere('member_role', 'dependant'))
            ->distinct()->orderBy('family_group_id')->pluck('family_group_id')->map(strval(...))->all());
    }
}
