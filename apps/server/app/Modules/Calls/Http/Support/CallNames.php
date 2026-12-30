<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Support;

use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Doctors\Support\BookedWith;
use Illuminate\Support\Collection;

/** The names of the people of a call, from our own rows: LiveKit learns none (plan-WP-16 decision 3). Null when nobody gave one. */
final class CallNames
{
    public function __construct(private readonly BookedWith $doctors, private readonly PersonNames $names) {}

    /**
     * @param  Collection<int, CallParticipant>  $people
     * @return array<string, string|null> by login
     */
    public function of(Collection $people, ?string $doctorId): array
    {
        $names = $this->names->ofLogins($people->pluck('user_id')->filter()->values()->all());
        foreach ($people as $one) {
            if ($one->role === CallRole::Doctor->value && $one->user_id !== null) {
                $names[$one->user_id] = $this->doctor($doctorId)['name'];
            }
        }

        return $names;
    }

    /** @return array{name: string|null, title: string|null, photoSmallUrl: string|null, bmdcNumber: string|null} */
    public function doctor(?string $doctorId): array
    {
        return ($doctorId === null ? null : $this->doctors->doctors([$doctorId])[$doctorId] ?? null) ?? ['name' => null, 'title' => null, 'photoSmallUrl' => null, 'bmdcNumber' => null];
    }
}
