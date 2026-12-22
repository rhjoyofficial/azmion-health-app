<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Http\StaleWrite;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * The lock under which someone decides what others may see of a person (plan-WP-08 decisions 8 and 17): every family the
 * person is in, then the person, in the lock order of Families, so nobody leaves or joins between the question and the
 * write. The person is locked by a no-op UPDATE, not by FOR UPDATE: at REPEATABLE READ only a changed row makes the save
 * that waited fail and start again, and see that its page is old. The answers read before the lock are forgotten.
 *
 * The families are read before the locks and again after them (as decision 33 asks of its own paths): who joined one in
 * between is in a family nobody locked. Then the locks are let go and taken again in order, a few times at most.
 */
final class AccessLock
{
    private const int STARTS = 3;

    public function __construct(private readonly Families $families, private readonly PersonAccess $access) {}

    /** @throws StaleWrite when the families changed at every start: the caller's page is old */
    public function person(string $personId): Person
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('an access lock lives in a transaction');
        }
        for ($start = 1; $start <= self::STARTS; $start++) {
            // A savepoint of its own: rolling back to it lets the locks taken after it go.
            DB::beginTransaction();
            try {
                $settled = $this->lock($personId);
            } catch (Throwable $e) {
                DB::rollBack();

                throw $e;
            }
            if ($settled) {
                DB::commit();
                $this->access->forget();

                return Person::query()->findOrFail($personId);
            }
            DB::rollBack();
        }

        throw new StaleWrite;
    }

    /** Whether the families locked are still the families the person is in. */
    private function lock(string $personId): bool
    {
        $families = $this->familiesOf($personId);
        foreach ($families as $groupId) {
            $this->families->lock($groupId);
        }
        if (DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$personId]) === 0) {
            throw new NotFoundHttpException;
        }

        return $this->familiesOf($personId) === $families;
    }

    /** @return list<string> in lock order */
    private function familiesOf(string $personId): array
    {
        return array_values(FamilyMember::query()->where('person_id', $personId)->whereNull('left_at')->orderBy('family_group_id')
            ->pluck('family_group_id')->map(strval(...))->unique()->all());
    }
}
