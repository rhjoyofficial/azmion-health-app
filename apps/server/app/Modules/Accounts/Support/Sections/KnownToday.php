<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Sections;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\FormerFamily;
use Illuminate\Support\Facades\DB;

/** Whose name may stand in a copy of the data of a person: one rule for every section. */
final class KnownToday
{
    public function __construct(
        private readonly Families $families,
        private readonly FormerFamily $former,
        private readonly Clock $clock,
    ) {}

    /**
     * The logins whose name may stand in the copy: who manages the person today (of a removed dependant: the managers it
     * was removed from), and who cares for them under a live link. Anyone else gave the consent as somebody the family
     * may no longer know, so the copy says "a former member" (review RW8D1, M1).
     *
     * @return list<string>
     */
    public function of(string $personId): array
    {
        $managers = array_map(fn (User $user): string => $user->id,
            [...$this->families->managersOf(Person::query()->findOrFail($personId)), ...$this->former->managersOf($personId)]);
        $carers = DB::table('caregiver_links')->where('person_id', $personId)->where('status', 'active')
            ->where(fn ($live) => $live->whereNull('valid_until')->orWhere('valid_until', '>', $this->clock->now()))->pluck('caregiver_user_id')->map(strval(...))->all();

        return array_values([...$managers, ...$carers]);
    }
}
