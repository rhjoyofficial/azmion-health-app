<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Database\Casts\Bytea;
use App\Models\User;
use App\Modules\Accounts\Models\Person;

/**
 * Whom a health worker may help over one phone number (plan-WP-24 decisions 21 and 22, RL-06): the holder of an active patient account, and
 * the children that login looks after. Never the worker, nor anybody near them, through whichever login of the same number. An account that
 * is locked, closed or switched off answers as a number nobody has, with the same questions to the database.
 */
final readonly class HelpedPeople
{
    public function __construct(private PersonAccess $access, private PersonsNear $near, private Families $families) {}

    public function holder(User $worker, string $phoneHash): ?Person
    {
        $holder = Person::query()->open()->whereIn('user_id', User::query()->select('id')->where('phone_hash', Bytea::literal($phoneHash))
            ->where('account_kind', 'patient')->where('status', 'active'))->first();
        $near = $this->near->besidesHelping($worker);

        return $holder === null || in_array($holder->id, $near, true) ? null : $holder;
    }

    /** @return list<Person> the holder first, then the children by name; adults with an account of their own need their own phone */
    public function choices(User $worker, string $phoneHash): array
    {
        $holder = $this->holder($worker, $phoneHash);
        $login = $holder === null ? null : User::query()->find($holder->user_id);
        if ($holder === null || $login === null) {
            return [];
        }
        $near = $this->near->besidesHelping($worker);
        $children = Person::query()->open()->whereNull('user_id')->whereIn('id', $this->families->managedInRows([$login->id]))
            ->orderBy('display_name')->orderBy('id')->get()
            ->filter(fn (Person $child): bool => ! in_array($child->id, $near, true) && $this->access->basis($login, $child->id, Scope::Manage) === PersonBasis::FamilyManager);

        return [$holder, ...$children->values()->all()];
    }
}
