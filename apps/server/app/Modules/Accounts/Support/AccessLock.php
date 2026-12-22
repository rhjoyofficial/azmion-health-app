<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The lock under which someone decides what others may see of a person (plan-WP-08 decisions 8 and 17): every family the
 * person is in, then the person, in the lock order of Families, so nobody leaves or joins between the question and the
 * write. The person is locked by a no-op UPDATE, not by FOR UPDATE: at REPEATABLE READ only a changed row makes the save
 * that waited fail and start again, and see that its page is old. The answers read before the lock are forgotten.
 */
final class AccessLock
{
    public function __construct(private readonly Families $families, private readonly PersonAccess $access) {}

    public function person(string $personId): Person
    {
        $groups = FamilyMember::query()->where('person_id', $personId)->whereNull('left_at')->orderBy('family_group_id')->pluck('family_group_id');
        foreach ($groups->unique() as $groupId) {
            $this->families->lock((string) $groupId);
        }
        if (DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$personId]) === 0) {
            throw new NotFoundHttpException;
        }
        $this->access->forget();

        return Person::query()->findOrFail($personId);
    }
}
