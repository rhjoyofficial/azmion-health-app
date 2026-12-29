<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Support;

use App\Models\User;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Doctors\Support\DoctorDisplayName;

/** Who wrote the lines and sent the papers beside a call: a doctor with the title, everybody else with the name they gave. Null: none. */
final class Senders
{
    public function __construct(private readonly PersonNames $people, private readonly DoctorDisplayName $doctors) {}

    /**
     * @param  array<array-key, string>  $userIds
     * @return array<string, array{name: string|null, isDoctor: bool}> by login
     */
    public function of(array $userIds): array
    {
        $ids = array_values(array_unique($userIds));
        $doctorIds = array_values(User::query()->whereIn('id', $ids)->where('account_kind', 'doctor')->pluck('id')->all());
        $names = [...$this->people->ofLogins(array_diff($ids, $doctorIds)), ...$this->doctors->namesFor($doctorIds)];

        $senders = [];
        foreach ($ids as $id) {
            $senders[$id] = ['name' => $names[$id] ?? null, 'isDoctor' => in_array($id, $doctorIds, true)];
        }

        return $senders;
    }
}
